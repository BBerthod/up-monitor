<?php

namespace Tests\Unit\Services;

use App\Enums\CheckStatus;
use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorLighthouseScore;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\HealthScoreService;
use App\Services\KpiCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Unit tests for HealthScoreService.
 *
 * Cache note: CACHE_STORE=array (phpunit.xml) means each test starts with a
 * fresh in-memory cache. If a test needs a fresh score after mutating data,
 * call HealthScoreService::invalidateCache($team->id) before re-scoring.
 */
class HealthScoreServiceTest extends TestCase
{
    use RefreshDatabase;

    private HealthScoreService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(HealthScoreService::class);
    }

    // ──────────────────────────────────────────────────────────────────────
    // scoreForMonitor
    // ──────────────────────────────────────────────────────────────────────

    public function test_score_is_bounded_between_0_and_100(): void
    {
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
        ]);

        // Seed 10 UP checks in the last 7 days — high uptime.
        for ($i = 0; $i < 10; $i++) {
            MonitorCheck::create([
                'monitor_id' => $monitor->id,
                'status' => CheckStatus::UP,
                'response_time_ms' => 200,
                'status_code' => 200,
                'checked_at' => now()->subHours($i),
            ]);
        }

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertArrayHasKey('score', $result);
        $this->assertGreaterThanOrEqual(0, $result['score']);
        $this->assertLessThanOrEqual(100, $result['score']);
        $this->assertArrayHasKey('grade', $result);
        $this->assertArrayHasKey('trend', $result);
        $this->assertArrayHasKey('breakdown', $result);
    }

    public function test_perf_available_is_false_when_no_lighthouse_score_exists(): void
    {
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertFalse($result['breakdown']['perf']['available']);
        $this->assertNull($result['breakdown']['perf']['performance']);
        $this->assertEquals(50, $result['breakdown']['perf']['score']);
    }

    public function test_perf_ignores_a_latest_run_older_than_the_max_age(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 30, 'benchmark_index' => 1300, 'scored_at' => now()->subDays(31),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertFalse($result['breakdown']['perf']['available']);
        $this->assertNull($result['breakdown']['perf']['performance']);
        $this->assertEquals(50, $result['breakdown']['perf']['score']);
        $this->assertNotContains('perf', $result['coverage']['available']);
        $this->assertContains('perf', $result['coverage']['missing']);
    }

    public function test_perf_still_uses_a_latest_run_within_the_max_age(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 30, 'benchmark_index' => 1300, 'scored_at' => now()->subDays(29),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['perf']['available']);
        $this->assertEquals(30, $result['breakdown']['perf']['performance']);
        $this->assertContains('perf', $result['coverage']['available']);
    }

    public function test_perf_recent_window_is_unaffected_by_the_max_age(): void
    {
        config(['monitoring.health.perf_max_age_days' => 1]);
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 60, 'benchmark_index' => 1300, 'scored_at' => now()->subDays(3),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['perf']['available']);
        $this->assertEquals(60, $result['breakdown']['perf']['performance']);
    }

    public function test_perf_keeps_previous_score_when_latest_psi_worker_is_much_slower(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 85, 'benchmark_index' => 1352.5, 'scored_at' => now()->subHours(6),
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 56, 'benchmark_index' => 402.5, 'scored_at' => now(),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertEquals(85, $result['breakdown']['perf']['performance']);
    }

    public function test_perf_uses_median_when_workers_are_comparable(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 85, 'benchmark_index' => 1300, 'scored_at' => now()->subHours(6),
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => 56, 'benchmark_index' => 1250, 'scored_at' => now(),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertEquals(70.5, $result['breakdown']['perf']['performance']);
    }

    public function test_ttfb_available_is_false_when_no_kpi_snapshot_exists(): void
    {
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertFalse($result['breakdown']['ttfb']['available']);
        $this->assertNull($result['breakdown']['ttfb']['p95_ms']);
        $this->assertEquals(50, $result['breakdown']['ttfb']['score']);
    }

    public function test_uptime_value_is_100_when_no_checks_exist(): void
    {
        // Benefit-of-the-doubt convention: no checks → assume 100% uptime.
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertEquals(100, $result['breakdown']['uptime']['value']);
    }

    public function test_grade_is_a_for_near_perfect_monitor(): void
    {
        // Build a monitor that scores well on every scored dimension.
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
        ]);

        // All UP checks → 100% uptime.
        for ($i = 0; $i < 20; $i++) {
            MonitorCheck::create([
                'monitor_id' => $monitor->id,
                'status' => CheckStatus::UP,
                'response_time_ms' => 150,
                'status_code' => 200,
                'checked_at' => now()->subHours($i),
            ]);
        }

        // Derive the canonical site name exactly as the service does.
        $kpiCollector = app(KpiCollector::class);
        $site = $kpiCollector->siteNameFromUrl($monitor->url);

        // Position 1: reported as information, not part of the score.
        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::GSC->value,
            'metric' => 'position_28d',
            'value' => 1.0,
            'period_days' => 28,
            'captured_at' => now()->subHours(1),
        ]);

        // TTFB: 100ms → score 100.
        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'value' => 100.0,
            'period_days' => 1,
            'captured_at' => now()->subHours(1),
        ]);

        // Lighthouse performance 100.
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id,
            'performance' => 100,
            'scored_at' => now()->subHours(1),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertEquals('A', $result['grade']);
        $this->assertGreaterThanOrEqual(90, $result['score']);
    }

    public function test_missing_dimensions_do_not_drag_the_score_toward_fifty(): void
    {
        // A monitor with perfect uptime and no GSC / Lighthouse / TTFB
        // integration must not be graded on data that was never collected.
        // Before renormalisation this scored 70 ("C") on a flawless site.
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        for ($i = 0; $i < 20; $i++) {
            MonitorCheck::create([
                'monitor_id' => $monitor->id,
                'status' => CheckStatus::UP,
                'response_time_ms' => 150,
                'status_code' => 200,
                'checked_at' => now()->subHours($i),
            ]);
        }

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertSame(100, $result['score']);
        $this->assertSame('A', $result['grade']);
    }

    public function test_coverage_reports_which_dimensions_backed_the_score(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertSame(['uptime'], $result['coverage']['available']);
        $this->assertEqualsCanonicalizing(
            ['perf', 'ttfb'],
            $result['coverage']['missing'],
        );
    }

    public function test_coverage_ratio_is_one_when_every_core_dimension_has_data(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        KpiSnapshot::create([
            'site' => 'example.com',
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'value' => 100.0,
            'period_days' => 1,
            'captured_at' => now()->subHours(1),
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id,
            'performance' => 90,
            'scored_at' => now()->subHours(1),
        ]);

        $this->assertSame(1.0, $this->service->scoreForMonitor($monitor)['coverage']['ratio']);
    }

    public function test_coverage_ratio_is_the_covered_share_of_core_weight(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        // Only uptime has data: 0.40 of 0.70 core weight.
        $this->assertSame(0.5714, $this->service->scoreForMonitor($monitor)['coverage']['ratio']);
    }

    public function test_unavailable_dimensions_report_zero_effective_weight(): void
    {
        // The reported weight must be the one actually applied, so the UI never
        // shows a share for a dimension that contributed nothing.
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertSame(0.0, $result['breakdown']['perf']['weight']);
        $this->assertSame(0.0, $result['breakdown']['ttfb']['weight']);
        $this->assertSame(1.0, $result['breakdown']['uptime']['weight']);
    }

    public function test_result_contains_monitor_id_and_name(): void
    {
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com',
            'name' => 'example-site',
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertEquals($monitor->id, $result['monitor_id']);
        $this->assertEquals('example-site', $result['name']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // TTFB / perf rolling median (false-alert suppression)
    // ──────────────────────────────────────────────────────────────────────

    public function test_ttfb_score_uses_median_so_one_slow_night_does_not_collapse_the_grade(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $site = app(KpiCollector::class)->siteNameFromUrl($monitor->url);

        for ($i = 6; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::TTFB->value,
                'metric' => 'ttfb_p95_ms',
                'value' => 200.0,
                'period_days' => 1,
                'captured_at' => now()->subDays($i),
            ]);
        }

        // A single 03:00 capture at 5000 ms used to be latestFor() and scored 20.
        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'value' => 5000.0,
            'period_days' => 1,
            'captured_at' => now(),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['ttfb']['available']);
        $this->assertEquals(200.0, $result['breakdown']['ttfb']['p95_ms']);
        $this->assertEquals(100, $result['breakdown']['ttfb']['score']);
    }

    public function test_ttfb_score_stays_poor_when_the_whole_window_is_slow(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $site = app(KpiCollector::class)->siteNameFromUrl($monitor->url);

        for ($i = 6; $i >= 0; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::TTFB->value,
                'metric' => 'ttfb_p95_ms',
                'value' => 800.0,
                'period_days' => 1,
                'captured_at' => now()->subDays($i),
            ]);
        }

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['ttfb']['available']);
        $this->assertEquals(800.0, $result['breakdown']['ttfb']['p95_ms']);
        $this->assertEquals(20, $result['breakdown']['ttfb']['score']);
    }

    public function test_ttfb_falls_back_to_latest_snapshot_when_the_window_is_empty(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $site = app(KpiCollector::class)->siteNameFromUrl($monitor->url);

        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'value' => 200.0,
            'period_days' => 1,
            'captured_at' => now()->subDays(14),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['ttfb']['available']);
        $this->assertEquals(200.0, $result['breakdown']['ttfb']['p95_ms']);
        $this->assertEquals(100, $result['breakdown']['ttfb']['score']);
    }

    public function test_perf_score_uses_median_so_one_noisy_run_does_not_collapse_the_grade(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        for ($i = 6; $i >= 1; $i--) {
            MonitorLighthouseScore::factory()->create([
                'monitor_id' => $monitor->id,
                'performance' => 90,
                'benchmark_index' => 1300,
                'scored_at' => now()->subDays($i),
            ]);
        }

        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id,
            'performance' => 20,
            'benchmark_index' => 1280,
            'scored_at' => now(),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['perf']['available']);
        $this->assertEquals(90, $result['breakdown']['perf']['performance']);
        $this->assertEquals(90, $result['breakdown']['perf']['score']);
    }

    public function test_perf_score_stays_poor_when_the_whole_window_is_slow(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        for ($i = 6; $i >= 0; $i--) {
            MonitorLighthouseScore::factory()->create([
                'monitor_id' => $monitor->id,
                'performance' => 40,
                'benchmark_index' => 1300,
                'scored_at' => now()->subDays($i),
            ]);
        }

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertTrue($result['breakdown']['perf']['available']);
        $this->assertEquals(40, $result['breakdown']['perf']['performance']);
        $this->assertEquals(40, $result['breakdown']['perf']['score']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // SEO is no longer part of the score
    // ──────────────────────────────────────────────────────────────────────

    private function seedUptime(Monitor $monitor, int $up, int $down, int $daysAgo = 0): void
    {
        $checks = array_merge(
            array_fill(0, $up, CheckStatus::UP),
            array_fill(0, $down, CheckStatus::DOWN),
        );

        foreach ($checks as $i => $status) {
            MonitorCheck::create([
                'monitor_id' => $monitor->id,
                'status' => $status,
                'response_time_ms' => 200,
                'status_code' => $status === CheckStatus::UP ? 200 : 500,
                'checked_at' => now()->subDays($daysAgo)->subMinutes($i + 1),
            ]);
        }
    }

    private function gscSnapshot(string $site, string $metric, float $value, int $daysAgo = 0): void
    {
        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::GSC->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo)->subMinutes(5),
        ]);
    }

    public function test_position_does_not_change_the_score(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $this->seedUptime($monitor, 20, 0);

        $this->gscSnapshot('example.com', 'position_28d', 3.0);
        $good = $this->service->scoreForMonitor($monitor);

        KpiSnapshot::query()->delete();
        $this->gscSnapshot('example.com', 'position_28d', 70.0);
        $bad = $this->service->scoreForMonitor($monitor);

        $this->assertSame($good['score'], $bad['score']);
        $this->assertSame(3.0, $good['seo_trend']['position']);
        $this->assertSame(70.0, $bad['seo_trend']['position']);
    }

    public function test_breakdown_has_no_seo_dimension(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $result = $this->service->scoreForMonitor($monitor);

        $this->assertArrayNotHasKey('seo', $result['breakdown']);
        $this->assertNotContains('seo', $result['coverage']['available']);
        $this->assertNotContains('seo', $result['coverage']['missing']);
    }

    public function test_core_weights_renormalise_without_seo(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $this->seedUptime($monitor, 20, 0);

        KpiSnapshot::create([
            'site' => 'example.com',
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'value' => 100.0,
            'period_days' => 1,
            'captured_at' => now()->subHours(1),
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id,
            'performance' => 0,
            'scored_at' => now()->subHours(1),
        ]);

        $result = $this->service->scoreForMonitor($monitor);

        // (0.40 * 100 + 0.20 * 0 + 0.10 * 100) / 0.70 = 71.4
        $this->assertSame(71, $result['score']);
    }

    public function test_result_exposes_seo_trend(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $this->gscSnapshot('example.com', 'clicks_28d', 100, 0);
        $this->gscSnapshot('example.com', 'clicks_28d', 80, 28);

        $trend = $this->service->scoreForMonitor($monitor)['seo_trend'];

        foreach (['level', 'metric', 'current', 'previous', 'change_pct', 'adjusted_pct', 'seasonally_adjusted', 'position'] as $key) {
            $this->assertArrayHasKey($key, $trend);
        }
        $this->assertSame('strong_up', $trend['level']);
    }

    public function test_site_without_gsc_has_insufficient_seo_trend(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $trend = $this->service->scoreForMonitor($monitor)['seo_trend'];

        $this->assertSame('insufficient_data', $trend['level']);
        $this->assertNull($trend['metric']);
        $this->assertNull($trend['position']);
    }

    public function test_trend_follows_uptime_only(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $this->seedUptime($monitor, 10, 0, 0);
        $this->seedUptime($monitor, 10, 0, 10);

        // Position collapses; it must not move the trend arrow.
        $this->gscSnapshot('example.com', 'position_28d', 2.0, 20);
        $this->gscSnapshot('example.com', 'position_28d', 60.0, 0);

        $this->assertSame('flat', $this->service->scoreForMonitor($monitor)['trend']);
    }

    public function test_trend_detects_uptime_drop(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);
        $this->seedUptime($monitor, 9, 1, 0);
        $this->seedUptime($monitor, 10, 0, 10);

        $this->assertSame('down', $this->service->scoreForMonitor($monitor)['trend']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // scoreForTeam
    // ──────────────────────────────────────────────────────────────────────

    public function test_score_for_team_sorts_sites_ascending_by_score(): void
    {
        $team = Team::factory()->create();

        // Monitor A: all UP → high score.
        $monitorGood = Monitor::factory()->create([
            'url' => 'https://good.example.com',
            'team_id' => $team->id,
        ]);
        for ($i = 0; $i < 10; $i++) {
            MonitorCheck::create([
                'monitor_id' => $monitorGood->id,
                'status' => CheckStatus::UP,
                'response_time_ms' => 100,
                'status_code' => 200,
                'checked_at' => now()->subHours($i),
            ]);
        }

        // Monitor B: all DOWN → low score.
        $monitorBad = Monitor::factory()->create([
            'url' => 'https://bad.example.com',
            'team_id' => $team->id,
        ]);
        for ($i = 0; $i < 10; $i++) {
            MonitorCheck::create([
                'monitor_id' => $monitorBad->id,
                'status' => CheckStatus::DOWN,
                'response_time_ms' => 5000,
                'status_code' => 500,
                'checked_at' => now()->subHours($i),
            ]);
        }

        $result = $this->service->scoreForTeam($team);

        $this->assertArrayHasKey('sites', $result);
        $this->assertArrayHasKey('computed_at', $result);
        $this->assertIsString($result['computed_at']);
        $this->assertCount(2, $result['sites']);

        // First site (index 0) must have a lower or equal score than the second.
        $this->assertLessThanOrEqual(
            $result['sites'][1]['score'],
            $result['sites'][0]['score']
        );
    }

    public function test_score_for_team_returns_computed_at_string(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create(['team_id' => $team->id]);

        $result = $this->service->scoreForTeam($team);

        $this->assertIsString($result['computed_at']);
        $this->assertNotEmpty($result['computed_at']);
    }

    public function test_score_for_team_excludes_inactive_monitors(): void
    {
        $team = Team::factory()->create();
        Monitor::factory()->create(['team_id' => $team->id, 'is_active' => true]);
        Monitor::factory()->inactive()->create(['team_id' => $team->id]);

        $result = $this->service->scoreForTeam($team);

        // Only the active monitor should appear.
        $this->assertCount(1, $result['sites']);
    }

    public function test_invalidate_cache_forces_fresh_computation(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create(['team_id' => $team->id]);

        // Prime the cache.
        $first = $this->service->scoreForTeam($team);

        // Invalidate + re-score (a second team ensures no cross-contamination).
        HealthScoreService::invalidateCache($team->id);
        $second = $this->service->scoreForTeam($team);

        // Both calls should return valid data (content is the same because
        // underlying data did not change, but the mechanism is exercised).
        $this->assertCount(count($first['sites']), $second['sites']);
    }

    public function test_score_for_team_equals_score_for_monitor_one_by_one(): void
    {
        $this->travelTo(now()->startOfSecond());

        $team = Team::factory()->create();
        $site = Site::factory()->create(['team_id' => $team->id, 'ad_networks' => ['adsense']]);
        $monitor = fn (string $url, ?int $siteId = null): Monitor => Monitor::factory()->create([
            'team_id' => $team->id, 'url' => $url, 'site_id' => $siteId,
        ]);

        $downThisWeek = $monitor('https://shop.example.com', $site->id);
        $downLastWeek = $monitor('https://shop.example.com/cart', $site->id);
        $noCheck = $monitor('https://empty.example.com');
        $edge = $monitor('https://edge.example.com');

        $this->seedUptime($downThisWeek, 2, 1);
        $this->seedUptime($downThisWeek, 3, 0, 10);
        $this->seedUptime($downLastWeek, 3, 0);
        $this->seedUptime($downLastWeek, 2, 1, 10);

        // Both bounds are inclusive: the check made exactly 7 days ago counts in
        // both weeks, the one made exactly 14 days ago in the previous week, the
        // one made a second earlier in none.
        $this->seedUptime($edge, 1, 0);
        foreach ([now()->subDays(7), now()->subDays(14), now()->subDays(14)->subSecond()] as $checkedAt) {
            MonitorCheck::factory()->down()->create(['monitor_id' => $edge->id, 'checked_at' => $checkedAt]);
        }
        MonitorCheck::factory()->create(['monitor_id' => $edge->id, 'checked_at' => now()->subDays(8)]);

        // 12 runs in the window (only the 10 latest count), then only older runs
        // (the latest from a slow worker), then a run too old, then none.
        foreach (range(0, 11) as $i) {
            MonitorLighthouseScore::factory()->create([
                'monitor_id' => $downThisWeek->id, 'performance' => 90 - $i * 5, 'benchmark_index' => $i === 3 ? 300 : 1300, 'scored_at' => now()->subHours($i * 12),
            ]);
        }
        foreach ([[40, 300, 9], [80, 1300, 10], [10, 1300, 11]] as [$performance, $benchmark, $daysAgo]) {
            MonitorLighthouseScore::factory()->create([
                'monitor_id' => $downLastWeek->id, 'performance' => $performance, 'benchmark_index' => $benchmark, 'scored_at' => now()->subDays($daysAgo),
            ]);
        }
        MonitorLighthouseScore::factory()->create(['monitor_id' => $edge->id, 'scored_at' => now()->subDays(40)]);

        foreach ([[KpiSource::TTFB, 'ttfb_p95_ms', 350, 1], [KpiSource::ADSENSE, 'earnings_28d', 50, 1], [KpiSource::ADSENSE, 'earnings_28d', 100, 20]] as [$source, $metric, $value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => 'shop.example.com', 'site_id' => $site->id, 'source' => $source->value, 'metric' => $metric,
                'value' => $value, 'period_days' => 28, 'captured_at' => now()->subDays($daysAgo),
            ]);
        }

        $assertSamePaths = function () use ($team): array {
            HealthScoreService::invalidateCache($team->id);
            $fromTeam = collect($this->service->scoreForTeam($team)['sites'])->keyBy('monitor_id');

            $this->assertCount(4, $fromTeam);
            foreach ($fromTeam as $id => $scored) {
                $this->assertSame($this->service->scoreForMonitor(Monitor::findOrFail($id)), $scored);
            }

            return $fromTeam->all();
        };

        $scores = $assertSamePaths();

        // The data set exercises what it claims to.
        $this->assertSame(66.67, $scores[$downThisWeek->id]['breakdown']['uptime']['value']);
        $this->assertSame('down', $scores[$downThisWeek->id]['trend']);
        $this->assertSame('up', $scores[$downLastWeek->id]['trend']);
        $this->assertSame(100.0, $scores[$noCheck->id]['breakdown']['uptime']['value']);
        $this->assertSame(50.0, $scores[$edge->id]['breakdown']['uptime']['value']);
        $this->assertSame('up', $scores[$edge->id]['trend']);
        $this->assertSame(65.0, $scores[$downThisWeek->id]['breakdown']['perf']['performance']);
        $this->assertSame(80.0, $scores[$downLastWeek->id]['breakdown']['perf']['performance']);
        $this->assertFalse($scores[$edge->id]['breakdown']['perf']['available']);
        $this->assertTrue($scores[$downLastWeek->id]['breakdown']['monetization']['applies']);
        $this->assertFalse($scores[$noCheck->id]['breakdown']['monetization']['applies']);

        // The team scopes only apply to a logged-in user.
        $this->actingAs(User::factory()->create(['team_id' => $team->id]));
        $this->assertSame($scores, $assertSamePaths());
    }

    public function test_score_for_team_query_count_does_not_grow_with_monitors_of_a_site(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->create(['team_id' => $team->id, 'ad_networks' => ['adsense']]);

        // One monitor with a recent Lighthouse run, one without.
        $addMonitors = function () use ($team, $site): void {
            foreach ([true, false] as $withRun) {
                $monitor = Monitor::factory()->create([
                    'team_id' => $team->id, 'site_id' => $site->id, 'url' => 'https://shop.example.com/'.fake()->unique()->uuid(),
                ]);
                $this->seedUptime($monitor, 2, 1);

                if ($withRun) {
                    MonitorLighthouseScore::factory()->create(['monitor_id' => $monitor->id]);
                }
            }
        };

        $countQueries = function (int $monitors) use ($team): int {
            HealthScoreService::invalidateCache($team->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertCount($monitors, $this->service->scoreForTeam($team)['sites']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $addMonitors();
        $before = $countQueries(2);

        $addMonitors();
        $addMonitors();

        $this->assertSame($before, $countQueries(6));
    }
}
