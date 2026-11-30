<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\SiteSeoBrief;
use App\Models\TrackedKeyword;
use App\Services\Serp\DataForSeoProvider;
use App\Services\Serp\NormalizedSerp;
use App\Services\Serp\SerpResultRecorder;
use App\Support\CircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SerpResultRecorderTest extends TestCase
{
    use RefreshDatabase;

    private const GOTO = 'https://google.com/goto?url=https%3A%2F%2Ffashionshop.fr%2F';

    private array $rawItems = [];

    private bool $providerFaked = false;

    public function test_records_every_item_best_organic_position_features_and_keyword_state(): void
    {
        $this->freezeSecond();
        $keyword = $this->keyword(['target_url' => 'http://WWW.shop.EXAMPLE.com/desks']);
        $task = SerpTask::factory()->for($keyword)->create();
        $checked = CarbonImmutable::now()->subMinutes(5);
        $serp = new NormalizedSerp($checked, [
            $this->item(1, 'competitor.test'),
            $this->item(4, 'www.EXAMPLE.com'),
            $this->item(2, 'shop.example.com', 'https://shop.example.com/desks/'),
            $this->item(3, 'OTHER.test'),
            $this->item(1, 'www.example.com', type: 'featured_snippet'),
            $this->item(1, '', type: 'ai_overview'),
            $this->item(1, '', type: 'people_also_ask'),
            $this->item(2, '', type: 'people_also_ask'),
            $this->item(1, 'example.com.evil.test'),
            $this->item(1, 'fakeexample.com'),
            $this->item(1, '', type: 'future_serp_feature'),
        ], [['domain' => 'blog.EXAMPLE.com', 'url' => 'https://blog.example.com/guide']]);

        $snapshot = app(SerpResultRecorder::class)->record($task, $serp);
        $this->assertSame(2, $snapshot->position);
        $this->assertSame('https://shop.example.com/desks/', $snapshot->our_url);
        $this->assertTrue($snapshot->target_matched);
        $this->assertSame(['featured_snippet', 'ai_overview', 'people_also_ask', 'future_serp_feature'], $snapshot->features);
        $this->assertTrue($snapshot->has_ai_overview);
        $this->assertTrue($snapshot->ai_overview_cites_us);
        $this->assertSame(20, $snapshot->depth);
        $this->assertTrue($snapshot->checked_at->equalTo($checked));
        $this->assertSame($task->id, $snapshot->serp_task_id);
        $this->assertCount(11, $snapshot->results);
        $this->assertCount(4, $snapshot->results->where('is_ours', true));
        $this->assertFalse($snapshot->results->firstWhere('domain', 'example.com.evil.test')->is_ours);
        $this->assertFalse($snapshot->results->firstWhere('domain', 'fakeexample.com')->is_ours);
        $this->assertSame(SerpTask::STATUS_DONE, $task->fresh()->status);
        $this->assertTrue($task->fresh()->completed_at->equalTo(now()));
        $keyword->refresh();
        $this->assertSame(2, $keyword->last_position);
        $this->assertTrue($keyword->last_checked_at->equalTo($checked));
        $this->assertTrue($keyword->last_seen_top20_at->equalTo($checked));
        $this->assertTrue($keyword->next_check_at->equalTo(now()->addDay()));
    }

    public function test_target_comparison_preserves_path_case_and_query_and_handles_missing_organic_result(): void
    {
        foreach ([
            ['https://example.com/Desks/', 'https://example.com/desks', false],
            ['https://example.com/desks?color=red', 'https://example.com/desks?color=blue', false],
            ['http://www.example.com/desks/', 'https://example.com/desks', true],
            ['https://example.com/desks', null, null],
            [null, 'https://example.com/desks', null],
        ] as [$target, $url, $expected]) {
            $keyword = $this->keyword(['target_url' => $target]);
            $task = SerpTask::factory()->for($keyword)->create();
            $snapshot = app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
                CarbonImmutable::now(), $url === null ? [] : [$this->item(3, 'example.com', $url)], [],
            ));
            $this->assertSame($expected, $snapshot->target_matched);
        }
    }

    public function test_unranked_keyword_with_a_target_has_no_target_match(): void
    {
        $keyword = $this->keyword(['target_url' => 'https://example.com/desks']);
        $task = SerpTask::factory()->for($keyword)->create();
        $snapshot = app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
            CarbonImmutable::now(), [$this->item(1, 'competitor.test'), $this->item(2, 'rival.test')], [],
        ));

        $this->assertNull($snapshot->position);
        $this->assertNull($snapshot->our_url);
        $this->assertNull($snapshot->target_matched);
    }

    public function test_ai_overview_without_our_citation_is_false_and_absent_overview_is_null(): void
    {
        foreach ([true, false] as $hasAi) {
            $task = SerpTask::factory()->for($this->keyword())->create();
            $snapshot = app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
                CarbonImmutable::now(), $hasAi ? [$this->item(1, '', type: 'ai_overview')] : [],
                [['domain' => 'competitor.test', 'url' => 'https://competitor.test/guide']],
            ));
            $this->assertSame($hasAi, $snapshot->has_ai_overview);
            $this->assertSame($hasAi ? false : null, $snapshot->ai_overview_cites_us);
        }
    }

    public function test_missing_organic_position_clears_position_but_preserves_last_seen_and_next_check(): void
    {
        $this->freezeSecond();
        $seen = now()->subDay();
        $keyword = $this->keyword(['last_position' => 5, 'last_seen_top20_at' => $seen]);
        $task = SerpTask::factory()->for($keyword)->create();
        $snapshot = app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
            CarbonImmutable::now(), [$this->item(1, 'competitor.test')], [],
        ));
        $this->assertNull($snapshot->position);
        $this->assertNull($snapshot->our_url);
        $this->assertNull($keyword->fresh()->last_position);
        $this->assertTrue($keyword->fresh()->last_seen_top20_at->equalTo($seen));
        $this->assertTrue($keyword->fresh()->next_check_at->equalTo(now()->addDay()));
    }

    public function test_duplicate_delivery_is_idempotent_and_older_results_do_not_replace_latest_position(): void
    {
        $this->freezeSecond();
        $keyword = $this->keyword(['last_position' => 1, 'last_checked_at' => now(), 'last_seen_top20_at' => now()]);
        $task = SerpTask::factory()->for($keyword)->create();
        $serp = new NormalizedSerp(CarbonImmutable::now()->subDay(), [$this->item(8, 'example.com')], []);
        $recorder = app(SerpResultRecorder::class);
        $snapshot = $recorder->record($task, $serp);
        $this->assertSame($snapshot->id, $recorder->record($task, $serp)->id);
        $this->assertDatabaseCount('serp_snapshots', 1);
        $this->assertDatabaseCount('serp_results', 1);
        $this->assertSame(1, $keyword->fresh()->last_position);
        $this->assertTrue($keyword->fresh()->last_checked_at->equalTo(now()));
        $this->assertTrue($keyword->fresh()->last_seen_top20_at->equalTo(now()));
    }

    public function test_result_write_failure_rolls_back_snapshot_task_and_keyword_updates(): void
    {
        $keyword = $this->keyword(['last_position' => 9]);
        $task = SerpTask::factory()->for($keyword)->create();
        Event::listen('eloquent.creating: '.SerpResult::class, function (): void {
            throw new RuntimeException('Result storage failed');
        });

        try {
            app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
                CarbonImmutable::now(), [$this->item(2, 'example.com')], [],
            ));
            $this->fail('Expected the result write to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Result storage failed', $e->getMessage());
        }

        $this->assertDatabaseCount('serp_snapshots', 0);
        $this->assertDatabaseCount('serp_results', 0);
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_at);
        $this->assertSame(9, $keyword->fresh()->last_position);
        $this->assertNull($keyword->fresh()->last_checked_at);
    }

    public function test_values_longer_than_their_columns_are_cut_instead_of_failing_the_recording(): void
    {
        $keyword = $this->keyword();
        $task = SerpTask::factory()->for($keyword)->create();
        $url = 'https://example.com/'.str_repeat('é', 2100);
        $item = ['title' => str_repeat('Ü', 300), 'domain' => 'example.com'] + $this->item(4, 'example.com', $url);
        $snapshot = app(SerpResultRecorder::class)->record($task, new NormalizedSerp(
            CarbonImmutable::now(), [$item, ['type' => str_repeat('t', 300), 'domain' => str_repeat('d', 300)] + $this->item(5, '')], [],
        ));

        $this->assertSame(4, $snapshot->position);
        $this->assertSame(mb_substr($url, 0, 2048), $snapshot->fresh()->our_url);
        $result = $snapshot->results()->where('rank_group', 4)->sole();
        $this->assertSame(str_repeat('Ü', 255), $result->title);
        $this->assertSame(mb_substr($url, 0, 2048), $result->url);
        $other = $snapshot->results()->where('rank_group', 5)->sole();
        $this->assertSame([str_repeat('t', 255), str_repeat('d', 255)], [$other->type, $other->domain]);
        $this->assertSame(SerpTask::STATUS_DONE, $task->fresh()->status);
    }

    public function test_goto_organic_with_url_breadcrumb_is_ours_without_storing_the_goto_url(): void
    {
        $keyword = $this->localKeyword(['target_url' => 'https://fashionshop.fr/']);
        $snapshot = $this->recordRaw($keyword, [
            $this->raw('organic', 1, ['domain' => 'competitor.test', 'url' => 'https://competitor.test/']),
            $this->raw('organic', 2, ['domain' => 'google.com', 'url' => self::GOTO, 'breadcrumb' => 'https://fashionshop.fr', 'website_name' => 'KW Collection']),
        ]);

        $this->assertSame(2, $snapshot->position);
        $this->assertNull($snapshot->our_url);
        $this->assertNull($snapshot->target_matched);
        $ours = $snapshot->results->firstWhere('rank_group', 2);
        $this->assertSame(['fashionshop.fr', null, true], [$ours->domain, $ours->url, $ours->is_ours]);
        $this->assertSame(2, $keyword->fresh()->last_position);
    }

    public function test_goto_organic_with_text_breadcrumb_is_not_attributed_even_when_the_name_matches_a_brand_term(): void
    {
        $keyword = $this->localKeyword(brief: ['brand_terms' => ['fashionshop']]);
        $snapshot = $this->recordRaw($keyword, [
            $this->raw('organic', 1, ['domain' => 'google.com', 'url' => self::GOTO, 'breadcrumb' => 'Plus de 200 abonnés', 'website_name' => 'Instagram · fashionshop_officiel']),
        ]);

        $this->assertNull($snapshot->position);
        $this->assertNull($snapshot->our_url);
        $result = $snapshot->results->sole();
        $this->assertSame(['google.com', null, false], [$result->domain, $result->url, $result->is_ours]);
    }

    public function test_knowledge_panel_ownership_is_recorded_apart_from_the_organic_position(): void
    {
        foreach ([['https://fashionshop.fr/', true], ['https://fr.wikipedia.org/wiki/Bijou', false], [null, null]] as [$url, $expected]) {
            $items = [$this->raw('organic', 1, ['domain' => 'competitor.test'])];
            if ($url !== null) {
                $items[] = $this->raw('knowledge_graph', 1, ['url' => $url, 'title' => 'KW Collection']);
            }
            $snapshot = $this->recordRaw($this->localKeyword(), $items);
            $this->assertSame($expected, $snapshot->knowledge_panel_ours);
            $this->assertNull($snapshot->position);
            $this->assertNull($snapshot->local_pack_position);
        }
    }

    public function test_desktop_local_pack_entry_is_recognised_by_its_domain(): void
    {
        $snapshot = $this->recordRaw($this->localKeyword(), [
            $this->raw('local_pack', 1, ['domain' => 'bijoux.test', 'title' => 'Bijoux Lyon']),
            $this->raw('local_pack', 2, ['domain' => 'www.fashionshop.fr', 'url' => 'https://www.fashionshop.fr/', 'title' => 'Boutique KW']),
        ]);

        $this->assertSame(2, $snapshot->local_pack_position);
        $this->assertNull($snapshot->position);
        $this->assertNull($snapshot->our_url);
        $this->assertSame(['local_pack'], $snapshot->features);
        $this->assertSame([false, true], $snapshot->results->sortBy('rank_group')->pluck('is_ours')->all());
    }

    public function test_mobile_hotels_pack_entry_is_recognised_by_the_business_name(): void
    {
        $keyword = $this->localKeyword(brief: ['business_name' => 'Woodbuilder', 'brand_terms' => null]);
        $snapshot = $this->recordRaw($keyword, [
            $this->raw('organic', 1, ['domain' => 'competitor.test']),
            $this->raw('hotels_pack', 1, ['title' => 'Adresses', 'items' => [
                ['type' => 'hotels_pack_element', 'title' => 'Le Comptoir', 'domain' => 'www.google.com', 'url' => self::GOTO],
                ['type' => 'hotels_pack_element', 'title' => 'Woodbuilder', 'domain' => 'www.google.com', 'url' => self::GOTO],
                ['type' => 'hotels_pack_element', 'title' => 'Woodbuilderxpress', 'domain' => 'www.google.com', 'url' => self::GOTO],
            ]]),
        ]);

        $this->assertSame(2, $snapshot->local_pack_position);
        $this->assertNull($snapshot->position);
        $local = $snapshot->results->where('type', 'local_pack')->sortBy('rank_group')->values();
        $this->assertSame([1, 2, 3], $local->pluck('rank_group')->all());
        $this->assertSame([false, true, false], $local->pluck('is_ours')->all());
        $this->assertSame(['', '', ''], $local->pluck('domain')->all());
        $this->assertSame([null, null, null], $local->pluck('url')->all());
    }

    public function test_brand_terms_match_whole_words_and_too_short_names_are_ignored(): void
    {
        $places = fn (): array => [$this->raw('hotels_pack', 1, ['items' => [
            ['type' => 'hotels_pack_element', 'title' => 'KW Bar', 'domain' => 'www.google.com'],
            ['type' => 'hotels_pack_element', 'title' => 'Woodbuilderlyon', 'domain' => 'www.google.com'],
            ['type' => 'hotels_pack_element', 'title' => 'Brasserie Woodbuilder-Lyon', 'domain' => 'www.google.com'],
        ]])];

        $snapshot = $this->recordRaw($this->localKeyword(brief: ['business_name' => 'KW', 'brand_terms' => ['K', 'Woodbuilder Lyon']]), $places());
        $this->assertSame(3, $snapshot->local_pack_position);
        $this->assertSame([false, false, true], $snapshot->results->sortBy('rank_group')->pluck('is_ours')->all());

        $snapshot = $this->recordRaw($this->localKeyword(brief: ['business_name' => 'KW', 'brand_terms' => ['Tö', ' B ']]), $places());
        $this->assertNull($snapshot->local_pack_position);
        $this->assertSame([false, false, false], $snapshot->results->pluck('is_ours')->all());
    }

    public function test_site_without_seo_brief_still_matches_local_entries_by_domain_only(): void
    {
        $keyword = $this->localKeyword(brief: null);
        $snapshot = $this->recordRaw($keyword, [
            $this->raw('hotels_pack', 1, ['items' => [
                ['type' => 'hotels_pack_element', 'title' => 'KW Collection', 'domain' => 'www.google.com', 'url' => self::GOTO],
            ]]),
        ]);
        $this->assertNull($snapshot->local_pack_position);
        $this->assertFalse($snapshot->results->sole()->is_ours);

        $snapshot = $this->recordRaw($this->localKeyword(brief: null), [
            $this->raw('local_pack', 1, ['domain' => 'fashionshop.fr', 'title' => 'KW Collection']),
        ]);
        $this->assertSame(1, $snapshot->local_pack_position);
    }

    private function localKeyword(array $attributes = [], ?array $brief = []): TrackedKeyword
    {
        $site = Site::factory()->create(['primary_domain' => 'fashionshop.fr', 'domains' => []]);
        if ($brief !== null) {
            SiteSeoBrief::factory()->for($site)->create($brief + ['business_name' => null, 'brand_terms' => null]);
        }

        return TrackedKeyword::factory()->for($site)->create($attributes);
    }

    private function raw(string $type, int $rank, array $fields = []): array
    {
        return $fields + ['type' => $type, 'rank_group' => $rank, 'rank_absolute' => $rank, 'title' => 'Result'];
    }

    /** Runs a DataForSEO-shaped response through the provider, then the recorder. */
    private function recordRaw(TrackedKeyword $keyword, array $items): SerpSnapshot
    {
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        CircuitBreaker::reset('dataforseo');
        $this->rawItems = $items;
        if (! $this->providerFaked) {
            // One fake whose body follows the current items: stacked fakes would keep the first response.
            Http::fake(fn () => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [
                ['datetime' => '2026-11-15 08:00:00 +00:00', 'items' => $this->rawItems],
            ]]]]));
            $this->providerFaked = true;
        }
        $serp = app(DataForSeoProvider::class)->fetch('test-id');

        return app(SerpResultRecorder::class)->record(SerpTask::factory()->for($keyword)->create(), $serp)->load('results');
    }

    private function keyword(array $attributes = []): TrackedKeyword
    {
        return TrackedKeyword::factory()->for(Site::factory()->create([
            'primary_domain' => 'WWW.Example.com', 'domains' => ['example.com', 'www.other.test'],
        ]))->create($attributes + ['next_check_at' => now()->addDay()]);
    }

    private function item(int $rank, string $domain, ?string $url = null, string $type = 'organic'): array
    {
        return ['rank_absolute' => $rank + 2, 'rank_group' => $rank, 'type' => $type,
            'domain' => $domain, 'url' => $url, 'title' => 'Example result'];
    }
}
