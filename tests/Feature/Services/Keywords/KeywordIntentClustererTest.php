<?php

namespace Tests\Feature\Services\Keywords;

use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Keywords\KeywordIntentClusterer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KeywordIntentClustererTest extends TestCase
{
    use RefreshDatabase;

    public function test_groups_spellings_that_only_differ_by_accents_plurals_and_stop_words(): void
    {
        $site = Site::factory()->create();
        $pivot = TrackedKeyword::factory()->for($site)->create(['keyword' => 'enigme logique']);
        $accent = TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigmes de logique']);
        $stopWords = TrackedKeyword::factory()->for($site)->create(['keyword' => 'une énigme avec la logique']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigme logique avec réponse']);

        $this->assertSame([[$pivot->id, [[$accent->id, 'lexical', 0], [$stopWords->id, 'lexical', 0]]]], $this->summary($site));
    }

    public function test_groups_keywords_sharing_five_organic_urls_but_not_four(): void
    {
        $site = Site::factory()->create();
        $five = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddle hard']);
        $fiveMate = TrackedKeyword::factory()->for($site)->create(['keyword' => 'difficult puzzle']);
        $four = TrackedKeyword::factory()->for($site)->create(['keyword' => 'joke short']);
        $fourMate = TrackedKeyword::factory()->for($site)->create(['keyword' => 'funny one liner']);
        $this->snapshot($five, ['https://a.test/1', 'https://b.test/1', 'https://c.test/1', 'https://d.test/1', 'https://e.test/1', 'https://f.test/1']);
        $this->snapshot($fiveMate, ['https://WWW.A.test/1/', 'https://b.test/1?utm=x', 'https://c.test/1#top', 'https://d.test/1', 'https://e.test/1', 'https://z.test/1']);
        $this->snapshot($four, ['https://g.test/1', 'https://h.test/1', 'https://i.test/1', 'https://j.test/1', 'https://k.test/1']);
        $this->snapshot($fourMate, ['https://g.test/1', 'https://h.test/1', 'https://i.test/1', 'https://j.test/1', 'https://y.test/1']);

        $this->assertSame([[$five->id, [[$fiveMate->id, 'serp', 5]]]], $this->summary($site));
    }

    public function test_only_reads_organic_top_ten_results_of_the_latest_snapshot(): void
    {
        $site = Site::factory()->create();
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'alpha']);
        $second = TrackedKeyword::factory()->for($site)->create(['keyword' => 'beta']);
        $this->snapshot($first, ['https://a.test', 'https://b.test', 'https://c.test']);
        $this->snapshot($second, ['https://a.test', 'https://b.test', 'https://c.test'], now()->subWeek());
        $latest = $this->snapshot($second, ['https://a.test', 'https://b.test', 'https://x.test']);
        SerpResult::factory()->for($latest, 'snapshot')->create(['url' => 'https://c.test', 'type' => 'video']);
        SerpResult::factory()->for($latest, 'snapshot')->create(['url' => 'https://c.test', 'rank_group' => 11]);

        $this->assertSame([], $this->summary($site));
    }

    public function test_does_not_chain_keywords_linked_through_a_third(): void
    {
        config(['monitoring.keyword_serp.cluster_min_shared_urls' => 3]);
        $site = Site::factory()->create();
        $a = TrackedKeyword::factory()->for($site)->create(['keyword' => 'alpha', 'gsc_impressions_28d' => 30]);
        $b = TrackedKeyword::factory()->for($site)->create(['keyword' => 'beta', 'gsc_impressions_28d' => 20]);
        $c = TrackedKeyword::factory()->for($site)->create(['keyword' => 'gamma', 'gsc_impressions_28d' => 10]);
        $this->snapshot($a, ['https://1.test', 'https://2.test', 'https://3.test', 'https://4.test']);
        $this->snapshot($b, ['https://1.test', 'https://2.test', 'https://3.test', 'https://5.test', 'https://6.test', 'https://7.test']);
        $this->snapshot($c, ['https://5.test', 'https://6.test', 'https://7.test', 'https://8.test']);

        $this->assertSame([[$a->id, [[$b->id, 'serp', 3]]]], $this->summary($site));
    }

    public function test_never_compares_two_markets(): void
    {
        $site = Site::factory()->create();
        $en = TrackedKeyword::factory()->for($site)->create(['keyword' => 'enigme logique', 'market' => 'en']);
        $enMate = TrackedKeyword::factory()->for($site)->create(['keyword' => 'enigmes logiques', 'market' => 'en']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigme logique', 'market' => 'fr']);

        $this->assertSame('en', app(KeywordIntentClusterer::class)->clusters($site)[0]['market']);
        $this->assertSame([[$en->id, [[$enMate->id, 'lexical', 0]]]], $this->summary($site));
    }

    public function test_orders_the_representative_by_target_source_revenue_impressions_then_id(): void
    {
        $site = Site::factory()->create();
        $make = fn (string $keyword, array $attributes) => TrackedKeyword::factory()->for($site)->create(['keyword' => $keyword] + $attributes);
        $byId = $make('riddle', ['source' => 'manual']);
        $byImpressions = $make('riddles', ['source' => 'manual', 'gsc_impressions_28d' => 5]);
        $byRevenue = $make('the riddle', ['source' => 'manual', 'monthly_revenue' => 1, 'gsc_impressions_28d' => 1]);
        $gsc = $make('a riddle', ['source' => 'gsc', 'monthly_revenue' => 50, 'gsc_impressions_28d' => 900]);
        $target = $make('riddle for', ['source' => 'gsc', 'is_target' => true]);

        $this->assertSame([[$target->id, [
            [$byRevenue->id, 'lexical', 0], [$byImpressions->id, 'lexical', 0], [$byId->id, 'lexical', 0], [$gsc->id, 'lexical', 0],
        ]]], $this->summary($site));
    }

    public function test_keyword_without_signature_only_joins_by_spelling(): void
    {
        config(['monitoring.keyword_serp.cluster_min_shared_urls' => 2]);
        $site = Site::factory()->create();
        $pivot = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddle', 'gsc_impressions_28d' => 9]);
        $spelling = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddles']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'puzzle']);
        $tooFew = TrackedKeyword::factory()->for($site)->create(['keyword' => 'brain teaser']);
        $this->snapshot($pivot, ['https://a.test', 'https://b.test', 'https://c.test']);
        $this->snapshot($tooFew, ['https://a.test', 'https://b.test', '']);

        $this->assertSame([[$pivot->id, [[$spelling->id, 'lexical', 0]]]], $this->summary($site));
    }

    public function test_ignores_google_urls_in_signatures(): void
    {
        $site = Site::factory()->create();
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'alpha']);
        $second = TrackedKeyword::factory()->for($site)->create(['keyword' => 'beta']);
        $this->snapshot($first, ['https://www.google.com/search', 'https://a.test', 'https://b.test', 'https://c.test']);
        $this->snapshot($second, ['https://www.google.com/search', 'https://a.test', 'https://b.test', 'https://z.test']);

        $this->assertSame([], $this->summary($site));
    }

    public function test_skips_inactive_and_paused_keywords(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddle']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddles', 'tier' => 'paused']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'the riddle', 'active' => false]);

        $this->assertSame([], $this->summary($site));
    }

    /** @param  list<string>  $urls */
    private function snapshot(TrackedKeyword $keyword, array $urls, mixed $checkedAt = null): SerpSnapshot
    {
        $snapshot = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => $checkedAt ?? now()]);
        foreach ($urls as $rank => $url) {
            SerpResult::factory()->for($snapshot, 'snapshot')->create(['url' => $url, 'rank_group' => $rank + 1, 'rank_absolute' => $rank + 1]);
        }

        return $snapshot;
    }

    /** @return list<array{0: int, 1: list<array{0: int, 1: string, 2: int}>}> */
    private function summary(Site $site): array
    {
        return array_map(fn (array $cluster): array => [
            $cluster['pivot']->id,
            array_map(fn (array $member): array => [$member['keyword']->id, $member['reason'], $member['shared']], $cluster['members']),
        ], app(KeywordIntentClusterer::class)->clusters($site));
    }
}
