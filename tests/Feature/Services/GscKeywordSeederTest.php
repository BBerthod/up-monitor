<?php

namespace Tests\Feature\Services;

use App\Models\KeywordMetric;
use App\Models\Site;
use App\Models\SiteSeoBrief;
use App\Models\TrackedKeyword;
use App\Services\Keywords\GscKeywordSeeder;
use App\Services\Keywords\SeedQueryFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GscKeywordSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The seeder keeps only the rows whose captured_at equals the latest one, so
        // the rows of one capture must share the same second.
        $this->freezeTime();
    }

    public function test_only_latest_qualifying_queries_are_seeded_using_the_canonical_hostname(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'www.example.com', 'domains' => ['www.example.com'], 'primary_locale' => 'en-US']);
        foreach ([['good', 20, 10], ['low volume', 10, 9], ['low rank', 51, 100]] as [$query, $position, $impressions]) {
            KeywordMetric::factory()->create(compact('query', 'position', 'impressions') + ['clicks' => 1, 'captured_at' => now()]);
        }
        KeywordMetric::factory()->create(['query' => 'old', 'position' => 1, 'captured_at' => now()->subDay()]);

        $created = app(GscKeywordSeeder::class)->seed($site);

        $this->assertSame([['keyword' => 'good', 'market' => 'en']], $created);
        $this->assertDatabaseHas('tracked_keywords', ['source' => 'gsc', 'tier' => 'weekly', 'next_check_at' => null]);
    }

    public function test_cap_counts_all_active_keywords_and_existing_keywords_are_untouched(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 2]);
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US']);
        $existing = TrackedKeyword::factory()->for($site)->create(['keyword' => 'existing', 'tier' => 'daily', 'source' => 'seedr']);
        $before = $existing->fresh()->getAttributes();
        foreach (['existing' => 300, 'first' => 200, 'second' => 100] as $query => $impressions) {
            KeywordMetric::factory()->create(['query' => $query, 'impressions' => $impressions, 'position' => 5, 'clicks' => 1]);
        }

        app(GscKeywordSeeder::class)->seed($site);

        $this->assertSame($before, $existing->fresh()->getAttributes());
        $this->assertSame(2, $site->trackedKeywords()->count());
        $this->assertDatabaseHas('tracked_keywords', ['keyword' => 'first']);
        $this->assertDatabaseMissing('tracked_keywords', ['keyword' => 'second']);
    }

    public function test_dry_run_prints_candidates_without_writing(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US', 'is_active' => true]);
        KeywordMetric::factory()->create(['query' => 'preview', 'position' => 5, 'clicks' => 1]);

        $this->artisan('keywords:seed-from-gsc', ['--site' => $site->id, '--dry-run' => true])
            ->expectsOutput("{$site->id}\ten\tpreview")->assertSuccessful();
        $this->assertDatabaseCount('tracked_keywords', 0);
    }

    public function test_existing_inactive_keywords_are_never_reactivated_or_modified(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US']);
        foreach (['gsc', 'manual', 'seedr'] as $source) {
            $existing = TrackedKeyword::factory()->for($site)->create(['keyword' => $source, 'source' => $source, 'tier' => 'paused', 'active' => false]);
            $before = $existing->fresh()->getAttributes();
            KeywordMetric::factory()->create(['query' => $source, 'position' => 5, 'clicks' => 1]);
            app(GscKeywordSeeder::class)->seed($site);
            $this->assertSame($before, $existing->fresh()->getAttributes());
        }
        $this->assertSame(3, $site->trackedKeywords()->count());
    }

    public function test_match_key_folds_case_accents_quotes_dashes_and_blanks(): void
    {
        $this->assertSame('enigme difficile adulte', TrackedKeyword::matchKey('  Énigme   DIFFICILE adulte '));
        $this->assertSame('e e e a c u o a ss n oe', TrackedKeyword::matchKey('é è ê à ç ü ö ä ß ñ œ'));
        $this->assertSame("l'enigme", TrackedKeyword::matchKey('L’énigme'));
        $this->assertSame('"enigme"', TrackedKeyword::matchKey('« énigme »'));
        $this->assertSame('porte cles a b', TrackedKeyword::matchKey('Porte-clés_a - b'));
        $this->assertSame('énigme difficile', TrackedKeyword::normalize('Énigme  Difficile'));
    }

    public function test_only_the_most_seen_variant_is_created_and_an_inactive_variant_is_not_recreated(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US']);
        KeywordMetric::factory()->create(['query' => 'enigme facile', 'impressions' => 50, 'position' => 5, 'clicks' => 1]);
        KeywordMetric::factory()->create(['query' => 'énigme facile', 'impressions' => 90, 'position' => 5, 'clicks' => 1]);
        KeywordMetric::factory()->create(['query' => 'Jeu-Vidéo', 'impressions' => 40, 'position' => 5, 'clicks' => 1]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'jeu video', 'active' => false]);

        $created = app(GscKeywordSeeder::class)->seed($site);

        $this->assertSame([['keyword' => 'énigme facile', 'market' => 'en']], $created);
        $this->assertSame(2, $site->trackedKeywords()->count());
    }

    /** @return array<string, array{string, ?string}> */
    public static function queryReasons(): array
    {
        return [
            'straight quote' => ['"enigme" facile', 'E1'],
            'typographic quote' => ['“enigme” facile', 'E1'],
            'guillemets' => ['« enigme » facile', 'E1'],
            'site operator' => ['site:example.com enigme', 'E1'],
            'filetype' => ['enigme filetype:pdf', 'E1'],
            'inurl' => ['inurl:enigme', 'E1'],
            'intitle' => ['intitle:enigme', 'E1'],
            'OR' => ['enigme OR jeu', 'E1'],
            'exclusion' => ['enigme -jeu', 'E1'],
            'exclusion first' => ['-jeu enigme', 'E1'],
            'dash with blank is kept' => ['enigme - jeu', null],
            'compound dash is kept' => ['porte-cles enigme', null],
            'lowercase or is kept' => ['enigme or jeu', null],
            'eleven words' => ['un deux trois quatre cinq six sept huit neuf dix onze', 'E2'],
            'ten words' => ['un deux trois quatre cinq six sept huit neuf dix', null],
            'eighty one chars' => [str_repeat('abcdefghi ', 8).'x', 'E2'],
            'domain' => ['enigme example.com avis', 'E3'],
            'domain fr' => ['monsite.fr', 'E3'],
            'sku' => ['casque wh1000xm5', 'E4'],
            'sku with dash' => ['samsung sm-a556b', 'E4'],
            'short mixed token' => ['iphone 5g', null],
            'plain number' => ['top 2024 riddles', null],
            'plain' => ['escape game enfant', null],
        ];
    }

    #[DataProvider('queryReasons')]
    public function test_seed_query_filter_reasons(string $query, ?string $reason): void
    {
        $this->assertSame($reason, app(SeedQueryFilter::class)->reason($query));
    }

    public function test_blocked_terms_match_whole_words_only(): void
    {
        config(['monitoring.keyword_serp.seed_blocked_terms' => ['Dôme']]);
        $filter = app(SeedQueryFilter::class);

        $this->assertSame('E3', $filter->reason('avis dome premium'));
        $this->assertNull($filter->reason('domestique avis'));
    }

    public function test_filtered_queries_are_skipped_and_positions_21_to_50_are_seeded(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US']);
        foreach (['kept' => 35, 'site:foo.com x' => 3, 'casque wh1000xm5' => 3, 'too far' => 51] as $query => $position) {
            KeywordMetric::factory()->create(['query' => $query, 'position' => $position, 'impressions' => 50, 'clicks' => 1]);
        }

        $result = app(GscKeywordSeeder::class)->run($site);

        $this->assertSame([['keyword' => 'kept', 'market' => 'en']], $result['created']);
        $this->assertEqualsCanonicalizing([
            ['query' => 'site:foo.com x', 'reason' => 'E1'],
            ['query' => 'casque wh1000xm5', 'reason' => 'E4'],
        ], $result['skipped']);
        $this->assertSame(1, $site->trackedKeywords()->count());
    }

    public function test_a_site_without_clicks_on_the_latest_capture_is_not_seeded(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US', 'is_active' => true]);
        KeywordMetric::factory()->create(['query' => 'no traffic', 'position' => 5, 'impressions' => 50, 'clicks' => 0]);
        KeywordMetric::factory()->create(['query' => 'old traffic', 'position' => 5, 'impressions' => 50, 'clicks' => 9, 'captured_at' => now()->subDay()]);

        $this->assertSame([], app(GscKeywordSeeder::class)->seed($site));
        $this->assertDatabaseCount('tracked_keywords', 0);
        $this->artisan('keywords:seed-from-gsc', ['--site' => $site->id, '--dry-run' => true, '--explain' => true])
            ->expectsOutput("{$site->id}\tskipped\tE9\t-")->assertSuccessful();
    }

    public function test_explain_lists_skipped_queries_and_the_default_output_is_unchanged(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US', 'is_active' => true]);
        KeywordMetric::factory()->create(['query' => 'preview', 'position' => 5, 'clicks' => 1, 'impressions' => 90]);
        KeywordMetric::factory()->create(['query' => 'enigme -jeu', 'position' => 5, 'clicks' => 1, 'impressions' => 80]);

        $this->artisan('keywords:seed-from-gsc', ['--site' => $site->id, '--dry-run' => true, '--explain' => true])
            ->expectsOutput("{$site->id}\ten\tpreview")
            ->expectsOutput("{$site->id}\tskipped\tE1\tenigme -jeu")->assertSuccessful();
        $this->artisan('keywords:seed-from-gsc', ['--site' => $site->id, '--dry-run' => true])
            ->expectsOutput("{$site->id}\ten\tpreview")
            ->doesntExpectOutput("{$site->id}\tskipped\tE1\tenigme -jeu")->assertSuccessful();
        $this->assertDatabaseCount('tracked_keywords', 0);
    }

    public function test_a_site_that_opted_out_in_its_brief_is_not_seeded_and_explain_says_so(): void
    {
        $site = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US', 'is_active' => true]);
        SiteSeoBrief::factory()->for($site)->create(['keyword_seeding' => false]);
        KeywordMetric::factory()->create(['query' => 'preview', 'position' => 5, 'clicks' => 1, 'impressions' => 90]);

        $this->assertSame([], app(GscKeywordSeeder::class)->seed($site));
        $this->assertDatabaseCount('tracked_keywords', 0);
        $this->artisan('keywords:seed-from-gsc', ['--site' => $site->id, '--explain' => true])
            ->expectsOutput("{$site->id}\tskipped\tseeding_disabled\t-")->assertSuccessful();
        $this->assertDatabaseCount('tracked_keywords', 0);
    }

    public function test_a_site_with_a_brief_that_keeps_seeding_on_or_without_brief_is_seeded(): void
    {
        $with = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com'], 'primary_locale' => 'en-US']);
        SiteSeoBrief::factory()->for($with)->create();
        KeywordMetric::factory()->create(['query' => 'preview', 'position' => 5, 'clicks' => 1, 'impressions' => 90]);

        $this->assertSame([['keyword' => 'preview', 'market' => 'en']], app(GscKeywordSeeder::class)->seed($with));
        $this->assertTrue($with->seoBrief()->sole()->keyword_seeding);
    }
}
