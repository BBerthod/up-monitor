<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\KeywordMetric;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Services\KeywordTrendService;
use App\Services\KpiCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Tests for KeywordTrendService.
 *
 * The gap this closes: Up could say a site's average position had moved, never
 * WHICH keyword moved — and an aggregate hides the interesting case entirely,
 * since a site can hold a flat average while its best commercial keyword falls
 * off page one.
 */
class KeywordTrendServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeService(): KeywordTrendService
    {
        return new KeywordTrendService(app(KpiCollector::class));
    }

    private function makeMonitor(): Monitor
    {
        return Monitor::factory()->create([
            'url' => 'https://example.com',
            'team_id' => Team::factory()->create()->id,
        ]);
    }

    /**
     * Record one keyword observation.
     */
    private function record(
        string $query,
        float $position,
        \DateTimeInterface $at,
        float $impressions = 500,
        float $clicks = 20,
        string $page = 'https://example.com/a',
    ): void {
        KeywordMetric::create([
            'site' => 'example.com',
            'query' => $query,
            'page' => $page,
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 4) : 0,
            'position' => $position,
            'captured_at' => $at,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 1. Falling off page one with corroborating click loss is CRITICAL
    // ──────────────────────────────────────────────────────────────────────

    public function test_keyword_falling_off_page_one_with_click_loss_is_critical(): void
    {
        $monitor = $this->makeMonitor();

        // 80 -> 20 clicks per capture: 75 % lost and 60 clicks, above the absolute floor.
        foreach ([35, 34, 33] as $daysAgo) {
            $this->record('best drill', position: 4.0, at: now()->subDays($daysAgo), clicks: 80);
        }
        foreach ([3, 2, 1] as $daysAgo) {
            $this->record('best drill', position: 14.0, at: now()->subDays($daysAgo), clicks: 20);
        }

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->first();

        $this->assertNotNull($insight);
        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertSame('best drill', $insight->payload['drops'][0]['query']);
        $this->assertEquals(4.0, $insight->payload['drops'][0]['from']);
        $this->assertEquals(14.0, $insight->payload['drops'][0]['to']);
        $this->assertEquals(75.0, $insight->payload['drops'][0]['click_decline_pct']);
    }

    public function test_page_one_exit_with_a_steep_but_tiny_click_loss_is_only_a_warning(): void
    {
        $monitor = $this->makeMonitor();

        // -80 % of clicks, but only 10 clicks lost per capture.
        $this->record('small clicks', position: 4.0, at: now()->subDays(30), impressions: 500, clicks: 12);
        $this->record('small clicks', position: 14.0, at: now(), impressions: 500, clicks: 2);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertGreaterThanOrEqual(30, $insight->payload['drops'][0]['click_decline_pct']);
    }

    public function test_page_one_exit_with_stable_or_rising_clicks_is_not_critical(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('healthy traffic', position: 4.0, at: now()->subDays(30), clicks: 20);
        $this->record('healthy traffic', position: 14.0, at: now(), clicks: 22);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->first();

        $this->assertNotNull($insight);
        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 2. A slide deep in the results is not worth an alert
    // ──────────────────────────────────────────────────────────────────────

    public function test_drop_starting_beyond_the_position_ceiling_is_ignored(): void
    {
        $monitor = $this->makeMonitor();

        // 232 -> 237 and 34 -> 42: nobody was looking there, whatever the volume.
        $this->record('obscure query', position: 232.0, at: now()->subDays(30), impressions: 2000);
        $this->record('obscure query', position: 237.0, at: now(), impressions: 2000);
        $this->record('long tail', position: 34.0, at: now()->subDays(30), impressions: 2000);
        $this->record('long tail', position: 42.0, at: now(), impressions: 2000);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_drop_from_the_first_two_pages_is_a_warning_when_loss_is_significant(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('mid query', position: 18.0, at: now()->subDays(30), impressions: 600, clicks: 2);
        $this->record('mid query', position: 26.0, at: now(), impressions: 600, clicks: 2);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->first();

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
    }

    public function test_drop_with_few_clicks_lost_and_low_impressions_is_ignored(): void
    {
        $monitor = $this->makeMonitor();

        // Position 8 -> 15 but only 2 clicks lost and 200 impressions.
        $this->record('quiet query', position: 8.0, at: now()->subDays(30), impressions: 200, clicks: 3);
        $this->record('quiet query', position: 15.0, at: now(), impressions: 200, clicks: 1);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_drop_with_enough_clicks_lost_is_reported_despite_low_impressions(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('clicky query', position: 8.0, at: now()->subDays(30), impressions: 200, clicks: 10);
        $this->record('clicky query', position: 15.0, at: now(), impressions: 200, clicks: 2);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 3. Small moves are GSC averaging noise
    // ──────────────────────────────────────────────────────────────────────

    public function test_small_position_moves_are_ignored(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('stable query', position: 5.0, at: now()->subDays(30));
        $this->record('stable query', position: 7.0, at: now());

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 4. The volume gate reads the BASELINE, not the current value
    // ──────────────────────────────────────────────────────────────────────

    public function test_low_baseline_volume_keywords_are_ignored(): void
    {
        $monitor = $this->makeMonitor();

        // Only 5 impressions historically — the drop carries no signal.
        $this->record('rare query', position: 3.0, at: now()->subDays(30), impressions: 5);
        $this->record('rare query', position: 30.0, at: now(), impressions: 5);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_belfort_like_low_volume_position_jump_is_ignored(): void
    {
        $monitor = $this->makeMonitor();

        // Roughly two impressions/day over GSC's trailing 28-day capture: the
        // 8.9 → 14.1 movement is too thin to support a ranking alert.
        foreach ([35 => 8.8, 34 => 9.0, 33 => 8.9] as $daysAgo => $position) {
            $this->record('agence seo belfort', $position, now()->subDays($daysAgo), impressions: 56, clicks: 1);
        }
        foreach ([3 => 13.9, 2 => 14.1, 1 => 14.3] as $daysAgo => $position) {
            $this->record('agence seo belfort', $position, now()->subDays($daysAgo), impressions: 56, clicks: 1);
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_single_position_spike_does_not_trigger_when_window_average_is_stable(): void
    {
        $monitor = $this->makeMonitor();

        foreach ([35 => 8.0, 34 => 8.0, 33 => 8.0] as $daysAgo => $position) {
            $this->record('windowed query', $position, now()->subDays($daysAgo), impressions: 500, clicks: 20);
        }
        foreach ([3 => 8.0, 2 => 8.0, 1 => 23.0] as $daysAgo => $position) {
            $this->record('windowed query', $position, now()->subDays($daysAgo), impressions: 500, clicks: 20);
        }

        // Latest-point comparison saw 8 → 23; the current weighted mean is 13,
        // exactly five positions worse, so raise the threshold to isolate the
        // rolling-average behaviour from the inclusive delta boundary.
        config()->set('monitoring.keyword_tracking.drop_min_positions', 6);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_keyword_that_collapsed_to_a_handful_of_impressions_is_not_reported(): void
    {
        $monitor = $this->makeMonitor();

        // 4 impressions: the current position is an average over almost nothing.
        // A keyword that really vanished is a site-level TRAFFIC_CHANGE matter.
        $this->record('was important', position: 3.0, at: now()->subDays(30), impressions: 2000);
        $this->record('was important', position: 40.0, at: now(), impressions: 4);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_seasonal_campsite_keyword_with_tiny_current_volume_is_not_reported(): void
    {
        $monitor = $this->makeMonitor();

        // A seasonal campsite keyword: about 1,500 impressions per capture in
        // summer at position 3, only 4 impressions now at position 10, clicks down.
        foreach ([40, 35, 31] as $daysAgo) {
            $this->record('campsite near lake', position: 3.0, at: now()->subDays($daysAgo), impressions: 1500, clicks: 60);
        }
        foreach ([3, 1] as $daysAgo) {
            $this->record('campsite near lake', position: 10.0, at: now()->subDays($daysAgo), impressions: 4, clicks: 0);
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_real_collapse_on_large_volume_is_still_detected_as_critical(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('big keyword', position: 3.0, at: now()->subDays(30), impressions: 3000, clicks: 300);
        $this->record('big keyword', position: 14.0, at: now(), impressions: 600, clicks: 40);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $drop = $insight->payload['drops'][0];
        $this->assertEquals(3000, $drop['impressions']);
        $this->assertEquals(600, $drop['impressions_now']);
        $this->assertEquals(300, $drop['clicks_before']);
        $this->assertEquals(40, $drop['clicks_now']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 4b. Seasonality: a decline that repeats last year's is discounted
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Same big drop as above this year, plus fabricated captures one year back
     * (364 days, minus a day of margin for the current-period capture).
     */
    private function recordBigDropWithLastYear(float $lastYearBaselineClicks, float $lastYearCurrentClicks, float $lastYearImpressions = 3000): void
    {
        $this->record('big keyword', position: 3.0, at: now()->subDays(30), impressions: 3000, clicks: 300);
        $this->record('big keyword', position: 14.0, at: now(), impressions: 600, clicks: 40);

        $this->record('big keyword', position: 3.0, at: now()->subDays(30 + 364), impressions: $lastYearImpressions, clicks: $lastYearBaselineClicks);
        $this->record('big keyword', position: 3.0, at: now()->subDays(365), impressions: $lastYearImpressions, clicks: $lastYearCurrentClicks);
    }

    public function test_drop_following_last_years_seasonal_decline_is_informational(): void
    {
        $monitor = $this->makeMonitor();

        // This year -87 % of clicks; last year -80 % over the same windows: within tolerance.
        $this->recordBigDropWithLastYear(lastYearBaselineClicks: 300, lastYearCurrentClicks: 60);

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $drop = $insight->payload['drops'][0];
        $this->assertTrue($drop['seasonal']);
        $this->assertEquals(80.0, $drop['seasonal_reference']['click_decline_pct']);
        $this->assertSame(364, $drop['seasonal_reference']['offset_days']);
        $this->assertEquals(3000, $drop['seasonal_reference']['impressions_before']);
        $this->assertEquals(3000, $drop['seasonal_reference']['impressions_now']);
    }

    public function test_drop_much_worse_than_last_years_decline_keeps_its_severity(): void
    {
        $monitor = $this->makeMonitor();

        // Last year -10 %: this year's -87 % is far outside the tolerance.
        $this->recordBigDropWithLastYear(lastYearBaselineClicks: 300, lastYearCurrentClicks: 270);

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertFalse($insight->payload['drops'][0]['seasonal']);
        $this->assertArrayNotHasKey('seasonal_reference', $insight->payload['drops'][0]);
    }

    public function test_drop_is_not_seasonal_when_last_year_was_stable_or_growing(): void
    {
        $monitor = $this->makeMonitor();

        $this->recordBigDropWithLastYear(lastYearBaselineClicks: 300, lastYearCurrentClicks: 330);

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertFalse($insight->payload['drops'][0]['seasonal']);
    }

    public function test_rank_drop_with_stable_clicks_is_not_excused_by_last_years_decline(): void
    {
        $monitor = $this->makeMonitor();

        // Big rank loss, clicks flat this year; last year clicks fell 80 %.
        $this->record('big keyword', position: 3.0, at: now()->subDays(30), impressions: 3000, clicks: 300);
        $this->record('big keyword', position: 14.0, at: now(), impressions: 600, clicks: 300);
        $this->record('big keyword', position: 3.0, at: now()->subDays(30 + 364), impressions: 3000, clicks: 300);
        $this->record('big keyword', position: 3.0, at: now()->subDays(365), impressions: 3000, clicks: 60);

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertFalse($insight->payload['drops'][0]['seasonal']);
    }

    public function test_drop_without_last_year_data_is_unchanged(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('big keyword', position: 3.0, at: now()->subDays(30), impressions: 3000, clicks: 300);
        $this->record('big keyword', position: 14.0, at: now(), impressions: 600, clicks: 40);

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertFalse($insight->payload['drops'][0]['seasonal']);
    }

    public function test_last_year_below_the_impression_floor_is_ignored(): void
    {
        $monitor = $this->makeMonitor();

        // Last year would read as a seasonal decline, but on 50 impressions: not exploitable.
        $this->recordBigDropWithLastYear(lastYearBaselineClicks: 300, lastYearCurrentClicks: 60, lastYearImpressions: 50);

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->sole();

        $this->assertEquals(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertFalse($insight->payload['drops'][0]['seasonal']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 4c. Seasonality without stored history: last year comes from Search Console
    // ──────────────────────────────────────────────────────────────────────

    /**
     * A monitor with a Search Console property, and a campsite-shaped drop this year:
     * 80 -> 27 clicks (-66 %), position 3.5 -> 10.6, nothing stored for last year.
     */
    private function makeCampsiteDrop(): Monitor
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        config([
            'services.google.client_email' => 'test-sa@test-project.iam.gserviceaccount.com',
            'services.google.private_key' => $pem,
        ]);

        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
            'team_id' => $site->team_id,
            'site_id' => $site->id,
        ]);

        $this->record('camping', position: 3.5, at: now()->subDays(30), impressions: 962, clicks: 80);
        $this->record('camping', position: 10.6, at: now(), impressions: 475, clicks: 27);

        return $monitor;
    }

    private function fakeSearchConsole(float $baselineClicks, float $currentClicks): void
    {
        $row = fn (float $clicks): array => ['rows' => [['keys' => ['camping'], 'clicks' => $clicks, 'impressions' => 4000]]];

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::sequence()
                ->push($row($baselineClicks))
                ->push($row($currentClicks)),
        ]);
    }

    private function dropInsight(): Insight
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::KEYWORD_DROP->value)->sole();
    }

    public function test_missing_history_is_read_from_search_console_and_marks_a_seasonal_drop(): void
    {
        $this->travelTo('2026-11-24 04:00:00');
        $monitor = $this->makeCampsiteDrop();
        // 400 clicks over 56 days = 200 per 28 days, then 70 over 28 days: -65 % last year too.
        $this->fakeSearchConsole(400, 70);

        $this->makeService()->detectForMonitor($monitor);

        $insight = $this->dropInsight();
        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertTrue($insight->payload['drops'][0]['seasonal']);
        $this->assertEquals(65.0, $insight->payload['drops'][0]['seasonal_reference']['click_decline_pct']);

        $ranges = Http::recorded(fn ($request) => str_contains($request->url(), 'searchAnalytics'))
            ->map(fn (array $pair): array => [$pair[0]['startDate'], $pair[0]['endDate']])
            ->values()
            ->all();
        $this->assertSame([['2025-08-19', '2025-10-13'], ['2025-10-14', '2025-11-10']], $ranges);
    }

    public function test_flat_last_year_in_search_console_keeps_the_severity(): void
    {
        $monitor = $this->makeCampsiteDrop();
        $this->fakeSearchConsole(400, 200);

        $this->makeService()->detectForMonitor($monitor);

        $this->assertEquals(InsightSeverity::CRITICAL, $this->dropInsight()->severity);
        $this->assertFalse($this->dropInsight()->payload['drops'][0]['seasonal']);
    }

    public function test_search_console_failure_keeps_the_current_behaviour_and_warns(): void
    {
        $monitor = $this->makeCampsiteDrop();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::response([], 500),
        ]);
        Log::spy();

        $this->makeService()->detectForMonitor($monitor);

        $this->assertEquals(InsightSeverity::CRITICAL, $this->dropInsight()->severity);
        $this->assertFalse($this->dropInsight()->payload['drops'][0]['seasonal']);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_search_console_is_not_called_when_history_covers_last_year(): void
    {
        $monitor = $this->makeCampsiteDrop();
        $this->record('camping', position: 3.0, at: now()->subDays(30 + 364), impressions: 962, clicks: 80);
        $this->record('camping', position: 3.0, at: now()->subDays(365), impressions: 962, clicks: 80);
        Http::fake();

        $this->makeService()->detectForMonitor($monitor);

        Http::assertNothingSent();
        $this->assertFalse($this->dropInsight()->payload['drops'][0]['seasonal']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 5. A keyword with no baseline is new, not fallen
    // ──────────────────────────────────────────────────────────────────────

    public function test_new_keyword_without_baseline_is_not_a_drop(): void
    {
        $monitor = $this->makeMonitor();

        // Establish history for an unrelated query so a baseline capture exists.
        $this->record('other', position: 5.0, at: now()->subDays(30));
        $this->record('other', position: 5.0, at: now());
        $this->record('brand new', position: 45.0, at: now());

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 6. No history yet — normal during bootstrap, must stay silent
    // ──────────────────────────────────────────────────────────────────────

    public function test_no_baseline_history_produces_nothing(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('only today', position: 20.0, at: now());

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 7. Cannibalisation: one query, several pages
    // ──────────────────────────────────────────────────────────────────────

    public function test_detects_cannibalisation(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('drill review', position: 8.0, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('drill review', position: 12.0, at: $now, impressions: 400, page: 'https://example.com/b');

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->first();

        $this->assertNotNull($insight);
        // Structural content issue — never pages anyone.
        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame(2, $insight->payload['findings'][0]['pages']);
        $this->assertSame('drill review', $insight->payload['findings'][0]['query']);
    }

    public function test_single_page_query_is_not_cannibalisation(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('clean query', position: 8.0, at: now(), impressions: 900);

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_low_volume_cannibalisation_is_ignored(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Two pages splitting a query nobody searches for is not a problem.
        $this->record('tiny query', position: 8.0, at: $now, impressions: 20, page: 'https://example.com/a');
        $this->record('tiny query', position: 9.0, at: $now, impressions: 20, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    public function test_cannibalisation_ignores_queries_already_in_the_top_three(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // A brand query: the site already owns the top of the ranking.
        $this->record('example brand', position: 1.0, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('example brand', position: 9.0, at: $now, impressions: 400, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_ignores_a_dominant_page_with_redirected_leftovers(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Brand query: the home page holds ~95 % of the impressions in position 3.7,
        // old redirected URLs trail in positions 11 to 97.
        $this->record('example brand', position: 3.7, at: $now, impressions: 950, page: 'https://example.com/');
        foreach ([11.0, 25.0, 34.0, 48.0, 61.0, 80.0, 97.0] as $i => $position) {
            $this->record('example brand', position: $position, at: $now, impressions: 7, page: "https://example.com/old-{$i}");
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_ignores_a_top_ten_page_when_all_others_rank_beyond_twenty(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Local query: the right page ranks 3.9, but the impressions are spread
        // (no 80 % share); every other page sits in positions 27 to 66.
        $this->record('plumber example town', position: 3.9, at: $now, impressions: 150, page: 'https://example.com/town');
        foreach ([27.0, 33.0, 41.0, 52.0, 58.0, 66.0] as $i => $position) {
            $this->record('plumber example town', position: $position, at: $now, impressions: 40, page: "https://example.com/p-{$i}");
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_keeps_two_comparable_pages_both_beyond_the_top_ten(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('garden shed guide', position: 19.0, at: $now, impressions: 300, page: 'https://example.com/a');
        $this->record('garden shed guide', position: 28.0, at: $now, impressions: 280, page: 'https://example.com/b');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole();

        $this->assertSame('garden shed guide', $insight->payload['findings'][0]['query']);
    }

    public function test_cannibalisation_ignores_a_leader_far_ahead_of_every_other_page(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('web agency town', position: 28.3, at: $now, impressions: 377, page: 'https://example.com/a');
        $this->record('web agency town', position: 49.0, at: $now, impressions: 369, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_keeps_a_close_second_page_beyond_the_top_ten(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('web agency city', position: 12.8, at: $now, impressions: 164, page: 'https://example.com/a');
        $this->record('web agency city', position: 22.2, at: $now, impressions: 190, page: 'https://example.com/b');
        $this->record('web agency city', position: 59.6, at: $now, impressions: 11, page: 'https://example.com/c');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole();

        $this->assertSame('web agency city', $insight->payload['findings'][0]['query']);
    }

    public function test_cannibalisation_ignores_pages_beyond_position_thirty(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // One placed page; the others only show up deep in the results.
        $this->record('carport example town', position: 8.0, at: $now, impressions: 300, page: 'https://example.com/a');
        foreach ([45.0, 52.0, 67.0] as $i => $position) {
            $this->record('carport example town', position: $position, at: $now, impressions: 200, page: "https://example.com/p-{$i}");
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_ignores_a_single_page_in_the_top_thirty_beyond_the_top_ten(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Seen in production: "on 7 pages", but only one ranks (20.7); the six
        // others sit beyond position 30.
        $this->record('carport example area', position: 20.7, at: $now, impressions: 120, page: 'https://example.com/a');
        foreach ([32.0, 34.5, 38.0, 41.0, 47.0, 55.0] as $i => $position) {
            $this->record('carport example area', position: $position, at: $now, impressions: 60, page: "https://example.com/p-{$i}");
        }

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_flags_two_placed_pages_sharing_the_impressions(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('carport example city', position: 6.0, at: $now, impressions: 450, page: 'https://example.com/a');
        $this->record('carport example city', position: 9.0, at: $now, impressions: 400, page: 'https://example.com/b');
        $this->record('carport example city', position: 41.0, at: $now, impressions: 150, page: 'https://example.com/c');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $finding = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole()
            ->payload['findings'][0];

        $this->assertSame('carport example city', $finding['query']);
        $this->assertSame(2, $finding['pages']);
    }

    public function test_cannibalisation_does_not_count_a_placed_page_with_a_tiny_share(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Page b ranks 12 but carries only 5 % of the impressions: not a competitor,
        // so the query has a single competing page left.
        $this->record('carport example village', position: 6.0, at: $now, impressions: 950, page: 'https://example.com/a');
        $this->record('carport example village', position: 12.0, at: $now, impressions: 50, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_counts_only_useful_pages_next_to_a_tiny_one(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Three pages in the top 30; the one at 12 with 5 % is not counted.
        $this->record('carport example county', position: 14.0, at: $now, impressions: 500, page: 'https://example.com/a');
        $this->record('carport example county', position: 18.0, at: $now, impressions: 450, page: 'https://example.com/b');
        $this->record('carport example county', position: 12.0, at: $now, impressions: 50, page: 'https://example.com/c');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $finding = Insight::withoutGlobalScopes()->sole()->payload['findings'][0];

        $this->assertSame(2, $finding['pages']);
        $this->assertEquals(14.0, $finding['best_position']);
    }

    public function test_cannibalisation_ignores_site_operator_queries(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('site:example.com widgets', position: 8.0, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('site:example.com widgets', position: 12.0, at: $now, impressions: 400, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_keeps_real_findings_next_to_ignored_ones(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('example brand', position: 1.0, at: $now, impressions: 900, page: 'https://example.com/a');
        $this->record('example brand', position: 9.0, at: $now, impressions: 900, page: 'https://example.com/b');
        $this->record('drill review', position: 8.0, at: $now, impressions: 300, page: 'https://example.com/a');
        $this->record('drill review', position: 12.0, at: $now, impressions: 300, page: 'https://example.com/b');

        $this->makeService()->detectForMonitor($monitor);

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole();

        $this->assertCount(1, $insight->payload['findings']);
        $this->assertSame('drill review', $insight->payload['findings'][0]['query']);
    }

    public function test_cannibalisation_ignores_a_page_handover_in_progress(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // Two weeks ago page A held the query; today the 28-day window holds both
        // A (before) and B (after), and B has taken over the leading spot.
        $this->record('hard riddle', position: 9.0, at: $now->copy()->subDays(14), impressions: 1000, page: 'https://example.com/a');
        $this->record('hard riddle', position: 6.0, at: $now->copy()->subDays(14), impressions: 15, page: 'https://example.com/b');
        $this->record('hard riddle', position: 9.1, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('hard riddle', position: 5.4, at: $now, impressions: 610, page: 'https://example.com/b');

        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_cannibalisation_keeps_a_stable_split_across_captures(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('hard riddle', position: 9.0, at: $now->copy()->subDays(14), impressions: 500, page: 'https://example.com/a');
        $this->record('hard riddle', position: 6.0, at: $now->copy()->subDays(14), impressions: 490, page: 'https://example.com/b');
        $this->record('hard riddle', position: 9.1, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('hard riddle', position: 5.4, at: $now, impressions: 610, page: 'https://example.com/b');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole();

        $this->assertSame('hard riddle', $insight->payload['findings'][0]['query']);
    }

    public function test_cannibalisation_without_older_capture_is_still_flagged(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        $this->record('hard riddle', position: 9.1, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('hard riddle', position: 5.4, at: $now, impressions: 610, page: 'https://example.com/b');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_cannibalisation_of_a_query_absent_from_the_reference_capture_is_still_flagged(): void
    {
        $monitor = $this->makeMonitor();
        $now = now();

        // A reference capture exists, but this query is not in it (new query, or cut by the row limit).
        $this->record('other query', position: 4.0, at: $now->copy()->subDays(14), impressions: 600, page: 'https://example.com/c');
        $this->record('hard riddle', position: 9.1, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('hard riddle', position: 5.4, at: $now, impressions: 610, page: 'https://example.com/b');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));
        $this->assertSame('hard riddle', Insight::withoutGlobalScopes()->sole()->payload['findings'][0]['query']);
    }

    public function test_unchanged_finding_keeps_its_notification_state_on_the_next_run(): void
    {
        $monitor = $this->makeMonitor();
        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        $service = $this->makeService();
        $service->detectForMonitor($monitor);
        $insight = Insight::withoutGlobalScopes()->sole();
        $notifiedAt = now()->subHour()->startOfSecond();
        $insight->update(['notified_at' => $notifiedAt, 'snoozed_until' => now()->addDay()->startOfSecond()]);

        $this->assertSame(1, $service->detectForMonitor($monitor));

        $again = Insight::withoutGlobalScopes()->sole();
        $this->assertSame($insight->id, $again->id);
        $this->assertTrue($again->notified_at->equalTo($notifiedAt));
        $this->assertNotNull($again->snoozed_until);
    }

    public function test_changed_values_of_the_same_finding_update_the_insight_in_place(): void
    {
        $monitor = $this->makeMonitor();
        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now()->subDay());

        $service = $this->makeService();
        $service->detectForMonitor($monitor);
        $insight = Insight::withoutGlobalScopes()->sole();
        $insight->update(['notified_at' => now()->startOfSecond()]);

        $this->record('best drill', position: 24.0, at: now());
        $service->detectForMonitor($monitor);

        $again = Insight::withoutGlobalScopes()->sole();
        $this->assertSame($insight->id, $again->id);
        $this->assertNotNull($again->notified_at);
        $this->assertGreaterThan(14.0, $again->payload['drops'][0]['to']);
    }

    public function test_finding_that_is_gone_is_deleted_and_a_new_one_is_created_unnotified(): void
    {
        $monitor = $this->makeMonitor();
        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        $service = $this->makeService();
        $service->detectForMonitor($monitor);
        $old = Insight::withoutGlobalScopes()->sole();
        $old->update(['notified_at' => now()->startOfSecond()]);

        $this->record('hard riddle', position: 3.0, at: now()->subDays(30));
        $this->record('hard riddle', position: 18.0, at: now());
        KeywordMetric::where('query', 'best drill')->delete();
        $service->detectForMonitor($monitor);

        $this->assertModelMissing($old);
        $new = Insight::withoutGlobalScopes()->sole();
        $this->assertNull($new->notified_at);
        $this->assertSame('hard riddle', $new->payload['drops'][0]['query']);

        KeywordMetric::query()->delete();
        $this->assertSame(0, $service->detectForMonitor($monitor));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_failure_while_synchronising_keeps_the_previous_insights(): void
    {
        $monitor = $this->makeMonitor();
        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        $service = $this->makeService();
        $service->detectForMonitor($monitor);
        $old = Insight::withoutGlobalScopes()->sole();

        $this->record('hard riddle', position: 3.0, at: now()->subDays(30));
        $this->record('hard riddle', position: 18.0, at: now());
        KeywordMetric::where('query', 'best drill')->delete();
        Insight::creating(fn () => throw new \RuntimeException('boom'));

        try {
            $service->detectForMonitor($monitor);
            $this->fail('The failure must propagate.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertModelExists($old);
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_cannibalisation_top_n_is_filled_after_excluding_handovers(): void
    {
        config(['monitoring.keyword_tracking.cannibal_top_n' => 1]);

        $monitor = $this->makeMonitor();
        $now = now();
        $before = $now->copy()->subDays(14);

        // Highest volume, but a handover: B took the lead since the reference capture.
        $this->record('hard riddle', position: 9.0, at: $before, impressions: 1000, page: 'https://example.com/a');
        $this->record('hard riddle', position: 6.0, at: $before, impressions: 15, page: 'https://example.com/b');
        $this->record('hard riddle', position: 9.1, at: $now, impressions: 600, page: 'https://example.com/a');
        $this->record('hard riddle', position: 5.4, at: $now, impressions: 800, page: 'https://example.com/b');

        // Lower volume, stable split: a real cannibalisation.
        $this->record('drill review', position: 8.0, at: $before, impressions: 300, page: 'https://example.com/a');
        $this->record('drill review', position: 12.0, at: $before, impressions: 300, page: 'https://example.com/b');
        $this->record('drill review', position: 8.0, at: $now, impressions: 300, page: 'https://example.com/a');
        $this->record('drill review', position: 12.0, at: $now, impressions: 280, page: 'https://example.com/b');

        $this->assertSame(1, $this->makeService()->detectForMonitor($monitor));

        $insight = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_CANNIBALISATION->value)
            ->sole();

        $this->assertCount(1, $insight->payload['findings']);
        $this->assertSame('drill review', $insight->payload['findings'][0]['query']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 8. Idempotence
    // ──────────────────────────────────────────────────────────────────────

    public function test_reruns_replace_previous_unacknowledged_insights(): void
    {
        $monitor = $this->makeMonitor();

        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        $this->makeService()->detectForMonitor($monitor);
        $this->makeService()->detectForMonitor($monitor);

        $this->assertSame(1, Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->count());
    }

    // ──────────────────────────────────────────────────────────────────────
    // 9. A site's position for a query is weighted by page impressions
    // ──────────────────────────────────────────────────────────────────────

    public function test_query_position_is_weighted_by_impressions(): void
    {
        $monitor = $this->makeMonitor();
        $old = now()->subDays(30);

        // Baseline weighted position = (3×900 + 55×100) / 1000 = 8.2.
        // A best-page MIN would instead read 3 and falsely see an 11-position fall.
        $this->record('multi page', position: 3.0, at: $old, impressions: 900, page: 'https://example.com/a');
        $this->record('multi page', position: 55.0, at: $old, impressions: 100, page: 'https://example.com/b');
        $this->record('multi page', position: 14.0, at: now(), impressions: 1000, page: 'https://example.com/a');

        config()->set('monitoring.keyword_tracking.drop_min_positions', 6);

        // Weighted movement = 5.8, below the configured six-position floor.
        $this->assertSame(0, $this->makeService()->detectForMonitor($monitor));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 10. B3 regression — dedup keyed on site_id, not monitor_id
    // ──────────────────────────────────────────────────────────────────────

    /**
     * DispatchInsights picks a "representative" monitor per site (lowest id),
     * and that representative can change between runs. Before this fix,
     * purging on monitor_id left the previous representative's insight
     * orphaned forever — this test locks in that the purge now follows the
     * Site instead.
     */
    public function test_representative_change_purges_previous_representatives_insight(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->create(['team_id' => $team->id, 'primary_domain' => 'example.com']);

        // Same host, distinct path — a real HTTP monitor pair, not the
        // exact-URL duplicate the (team_id, normalized_url) unique index now
        // rejects. Only the shared site_id matters for this test.
        $monitorA = Monitor::factory()->create([
            'url' => 'https://example.com',
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        $monitorB = Monitor::factory()->create([
            'url' => 'https://example.com/b',
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);

        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        // Run 1: monitorA is the representative.
        $this->makeService()->detectForMonitor($monitorA);

        $first = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->whereNull('acknowledged_at')
            ->sole();
        $this->assertSame($monitorA->id, $first->monitor_id);

        // Run 2: the representative changed to monitorB.
        $this->makeService()->detectForMonitor($monitorB);

        $open = Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->whereNull('acknowledged_at')
            ->get();

        $this->assertCount(1, $open, 'The previous representative insight must be purged, not left orphaned.');
        $this->assertSame($monitorB->id, $open->first()->monitor_id);
        $this->assertSame($site->id, $open->first()->site_id);
    }

    public function test_purge_falls_back_to_hostname_when_monitor_has_no_site(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
            'team_id' => $team->id,
            'site_id' => null,
        ]);

        $this->record('best drill', position: 4.0, at: now()->subDays(30));
        $this->record('best drill', position: 14.0, at: now());

        $service = $this->makeService();
        $service->detectForMonitor($monitor);
        $service->detectForMonitor($monitor);

        $this->assertSame(1, Insight::withoutGlobalScopes()
            ->where('type', InsightType::KEYWORD_DROP->value)
            ->whereNull('acknowledged_at')
            ->count());
    }
}
