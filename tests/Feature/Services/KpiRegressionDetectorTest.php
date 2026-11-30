<?php

namespace Tests\Feature\Services;

use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class KpiRegressionDetectorTest extends TestCase
{
    use RefreshDatabase;

    private KpiRegressionDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        // Mock NotificationService so no jobs are dispatched during tests.
        $notificationMock = Mockery::mock(NotificationService::class);
        $notificationMock->shouldReceive('notifyBusinessKpi')->andReturn(null);
        $this->app->instance(NotificationService::class, $notificationMock);

        $this->detector = app(KpiRegressionDetector::class);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helper: create N snapshots for the past N days with the given value
    // ──────────────────────────────────────────────────────────────────────────

    private function seedSnapshots(
        string $site,
        KpiSource $source,
        string $metric,
        float $value,
        int $days = 10,
    ): void {
        for ($i = $days; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => $metric,
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($i),
            ]);
        }
    }

    private function makeSnapshot(string $site, KpiSource $source, string $metric, float $value): KpiSnapshot
    {
        return KpiSnapshot::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now(),
        ]);
    }

    /**
     * TTFB alerts need two consecutive collections: history at $baseline,
     * then $first collected (and analysed) twelve hours ago, then $second now.
     * Returns the latest snapshot, not yet analysed.
     */
    private function ttfbCollections(string $site, float $baseline, float $first, float $second): KpiSnapshot
    {
        $this->seedSnapshots($site, KpiSource::TTFB, 'ttfb_p50_ms', $baseline, days: 8);

        $this->travelTo(now()->subHours(12));
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', $first)]);
        $this->travelBack();

        return $this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', $second);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Severity: MAJOR on -25% over 7 days
    // ──────────────────────────────────────────────────────────────────────────

    public function test_creates_major_incident_when_delta_exceeds_major_threshold_7d(): void
    {
        $site = 'example.de';
        $source = KpiSource::GSC;
        $metric = 'impressions_28d';
        $baseline = 10_000.0;

        // Seed 8 days of history at baseline value.
        $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);

        // Current value: -26% (below the -25% major threshold).
        $current = $baseline * 0.74;
        $snapshot = $this->makeSnapshot($site, $source, $metric, $current);

        $this->detector->analyse($site, [$snapshot]);

        $incident = BusinessKpiIncident::where('site', $site)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->first();

        $this->assertNotNull($incident);
        $this->assertEquals(KpiRegressionSeverity::MAJOR->value, $incident->severity->value);
        $this->assertNull($incident->resolved_at);
    }

    public function test_engagement_rate_is_recorded_but_never_raises_an_incident(): void
    {
        $site = 'example.com';
        $this->seedSnapshots($site, KpiSource::GA4, 'engagement_rate_28d', 60.0, days: 8);

        // -50 %: would be a MAJOR regression for any other metric.
        $snapshot = $this->makeSnapshot($site, KpiSource::GA4, 'engagement_rate_28d', 30.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Severity: MINOR on -10% over 7 days (but not major)
    // ──────────────────────────────────────────────────────────────────────────

    public function test_creates_minor_incident_when_delta_is_minor_regression(): void
    {
        $site = 'example.com';
        $source = KpiSource::GSC;
        $metric = 'clicks_28d';
        $baseline = 1_000.0;

        $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);

        // Current: -15% (below -10% minor, above -25% major).
        $current = $baseline * 0.85;
        $snapshot = $this->makeSnapshot($site, $source, $metric, $current);

        $this->detector->analyse($site, [$snapshot]);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', $metric)->first();
        $this->assertNotNull($incident);
        $this->assertEquals(KpiRegressionSeverity::MINOR->value, $incident->severity->value);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // No incident when no regression
    // ──────────────────────────────────────────────────────────────────────────

    public function test_does_not_create_incident_when_no_regression(): void
    {
        $site = 'healthy.com';
        $source = KpiSource::GSC;
        $metric = 'impressions_28d';
        $baseline = 5_000.0;

        $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);

        // Current: -5% (below -10% minor threshold → no incident).
        $current = $baseline * 0.96;
        $snapshot = $this->makeSnapshot($site, $source, $metric, $current);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // No duplicate incident within same open window
    // ──────────────────────────────────────────────────────────────────────────

    public function test_does_not_create_duplicate_incident_when_one_already_open(): void
    {
        $site = 'example.de';
        $source = KpiSource::GSC;
        $metric = 'impressions_28d';
        $baseline = 10_000.0;

        $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);

        // Create an existing open incident.
        BusinessKpiIncident::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => $baseline,
            'current_value' => $baseline * 0.74,
            'delta_pct' => -26.0,
            'detected_at' => now()->subHours(2),
        ]);

        // Trigger analysis again with continued regression.
        $snapshot = $this->makeSnapshot($site, $source, $metric, $baseline * 0.72);
        $this->detector->analyse($site, [$snapshot]);

        // Should still be only 1 incident.
        $this->assertDatabaseCount('business_kpi_incidents', 1);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Auto-resolve when metric recovers above threshold
    // ──────────────────────────────────────────────────────────────────────────

    public function test_resolves_incident_when_metric_recovers_above_threshold(): void
    {
        $site = 'recovering.com';
        $source = KpiSource::GSC;
        $metric = 'impressions_28d';
        $baseline = 8_000.0;

        $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);

        // Open incident.
        $incident = BusinessKpiIncident::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => $baseline,
            'current_value' => $baseline * 0.70,
            'delta_pct' => -30.0,
            'detected_at' => now()->subDays(2),
        ]);

        // Recovery: value is now only -3% below baseline (within healthy range).
        $snapshot = $this->makeSnapshot($site, $source, $metric, $baseline * 0.97);
        $this->detector->analyse($site, [$snapshot]);

        $incident->refresh();
        $this->assertNotNull($incident->resolved_at);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // No baseline → no incident
    // ──────────────────────────────────────────────────────────────────────────

    public function test_no_incident_when_no_baseline_history(): void
    {
        $site = 'new-site.com';
        $source = KpiSource::TTFB;
        $metric = 'ttfb_p95_ms';

        // No previous snapshots — first ever snapshot.
        $snapshot = $this->makeSnapshot($site, $source, $metric, 5000.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // TTFB (higher-is-worse): regression when value increases significantly
    // ──────────────────────────────────────────────────────────────────────────

    public function test_creates_incident_for_ttfb_increase(): void
    {
        $site = 'slow-site.com';
        $metric = 'ttfb_p50_ms';

        // 500 → 700 ms on two collections: +40 % and +200 ms (major: +25 % and +150 ms).
        $snapshot = $this->ttfbCollections($site, baseline: 500.0, first: 700.0, second: 700.0);

        $this->detector->analyse($site, [$snapshot]);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', $metric)->first();
        $this->assertNotNull($incident);
        $this->assertEquals(KpiRegressionSeverity::MAJOR->value, $incident->severity->value);
    }

    public function test_ttfb_p95_is_recorded_but_never_raises_an_incident(): void
    {
        $site = 'one-slow-probe.com';
        $this->seedSnapshots($site, KpiSource::TTFB, 'ttfb_p95_ms', 100.0, days: 8);

        // The slowest of five probes: one slow answer moves it this much.
        $snapshot = $this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p95_ms', 450.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    public function test_an_open_ttfb_p95_incident_is_resolved_now_that_the_metric_is_not_analysed(): void
    {
        $site = 'legacy-p95.com';
        $incident = BusinessKpiIncident::create([
            'site' => $site,
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p95_ms',
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => 100,
            'current_value' => 450,
            'delta_pct' => 350,
            'detected_at' => now()->subDay(),
        ]);

        $snapshot = $this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p95_ms', 450.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_does_not_create_incident_when_position_is_stable(): void
    {
        $site = 'stable-rank.com';
        $source = KpiSource::GSC;
        $metric = 'position_28d';

        $this->seedSnapshots($site, $source, $metric, 5.0, days: 8);
        $snapshot = $this->makeSnapshot($site, $source, $metric, 5.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_does_not_create_incident_when_position_improves(): void
    {
        $site = 'better-rank.com';
        $source = KpiSource::GSC;
        $metric = 'position_28d';

        $this->seedSnapshots($site, $source, $metric, 8.0, days: 8);
        $snapshot = $this->makeSnapshot($site, $source, $metric, 4.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_creates_minor_incident_for_small_ttfb_increase(): void
    {
        $site = 'slightly-slow.com';
        $metric = 'ttfb_p50_ms';

        // 500 → 620 ms twice: +24 % and +120 ms (minor: +10 % and +100 ms; below major).
        $snapshot = $this->ttfbCollections($site, baseline: 500.0, first: 620.0, second: 620.0);

        $this->detector->analyse($site, [$snapshot]);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', $metric)->first();
        $this->assertNotNull($incident);
        $this->assertEquals(KpiRegressionSeverity::MINOR->value, $incident->severity->value);
        $this->assertEquals(24.0, (float) $incident->delta_pct);
        $this->assertNull($incident->resolved_at);
    }

    public function test_a_clear_ttfb_regression_raises_a_major_incident_on_the_second_collection(): void
    {
        $site = 'really-slow.com';
        $this->seedSnapshots($site, KpiSource::TTFB, 'ttfb_p50_ms', 80.0, days: 8);

        // First collection at 600 ms: not confirmed yet.
        $this->travelTo(now()->subHours(12));
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 600.0)]);
        $this->travelBack();
        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());

        // Second collection at 600 ms: confirmed, major.
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 600.0)]);

        $incident = BusinessKpiIncident::where('site', $site)->sole();
        $this->assertSame(KpiRegressionSeverity::MAJOR, $incident->severity);
        $this->assertEqualsWithDelta(80.0, (float) $incident->baseline_value, 0.01);
        $this->assertEqualsWithDelta(600.0, (float) $incident->current_value, 0.01);
    }

    public function test_a_single_slow_ttfb_collection_raises_nothing(): void
    {
        $site = 'one-slow-night.com';

        // 80 → 600 ms, then back to 85 ms.
        $snapshot = $this->ttfbCollections($site, baseline: 80.0, first: 600.0, second: 85.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    public function test_a_ttfb_rise_below_the_ms_floor_raises_nothing(): void
    {
        $site = 'fast-site.com';

        // 60 → 90 ms twice: +50 %, but only +30 ms.
        $snapshot = $this->ttfbCollections($site, baseline: 60.0, first: 90.0, second: 90.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    public function test_a_ttfb_rise_below_the_major_floor_is_only_minor(): void
    {
        $site = 'doubled-site.com';

        // 100 → 220 ms twice: +120 %, but +120 ms only clears the minor floor.
        $snapshot = $this->ttfbCollections($site, baseline: 100.0, first: 220.0, second: 220.0);

        $this->detector->analyse($site, [$snapshot]);

        $this->assertSame(KpiRegressionSeverity::MINOR, BusinessKpiIncident::where('site', $site)->sole()->severity);
    }

    public function test_ttfb_floor_and_confirmations_come_from_config(): void
    {
        config([
            'monitoring.kpi.ttfb_min_increase_ms.minor' => 0,
            'monitoring.kpi.ttfb_min_increase_ms.major' => 20,
            'monitoring.kpi.ttfb_confirmations' => 1,
        ]);

        $site = 'strict-team.com';
        $this->seedSnapshots($site, KpiSource::TTFB, 'ttfb_p50_ms', 60.0, days: 8);

        // One collection at 90 ms: +50 % and +30 ms, major with these settings.
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 90.0)]);

        $this->assertSame(KpiRegressionSeverity::MAJOR, BusinessKpiIncident::where('site', $site)->sole()->severity);
    }

    public function test_an_open_ttfb_incident_resolves_on_the_first_recovered_collection(): void
    {
        $site = 'recovering-site.com';
        $snapshot = $this->ttfbCollections($site, baseline: 80.0, first: 600.0, second: 600.0);
        $this->detector->analyse($site, [$snapshot]);
        $incident = BusinessKpiIncident::where('site', $site)->sole();

        $this->travelTo(now()->addHours(12));
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 85.0)]);
        $this->travelBack();

        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_resolves_open_position_incident_when_rank_is_stable_again(): void
    {
        $site = 'stable-again-rank.com';
        $source = KpiSource::GSC;
        $metric = 'position_28d';

        $this->seedSnapshots($site, $source, $metric, 5.0, days: 8);

        $incident = BusinessKpiIncident::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => 5.0,
            'current_value' => 12.0,
            'delta_pct' => 140.0,
            'detected_at' => now()->subDays(2),
        ]);

        $this->detector->analyse($site, [
            $this->makeSnapshot($site, $source, $metric, 5.0),
        ]);

        $incident->refresh();
        $this->assertNotNull($incident->resolved_at);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 30-day major regression (delta < -40% over 30d even if -10% over 7d)
    // ──────────────────────────────────────────────────────────────────────────

    public function test_creates_major_incident_from_30d_baseline(): void
    {
        $site = 'declining.com';
        $source = KpiSource::GSC;
        $metric = 'impressions_28d';

        // 30 days of history at a high value.
        for ($i = 35; $i >= 8; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => $metric,
                'value' => 10_000.0,
                'period_days' => 28,
                'captured_at' => now()->subDays($i),
            ]);
        }

        // Last 7 days: slight decline (only -5% over 7d → no 7d major).
        for ($i = 7; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => $metric,
                'value' => 9_500.0,
                'period_days' => 28,
                'captured_at' => now()->subDays($i),
            ]);
        }

        // Current: 5,800 (vs 30d baseline ~9,900 → -41% over 30d, but ~-39% over 7d).
        $snapshot = $this->makeSnapshot($site, $source, $metric, 5_800.0);

        $this->detector->analyse($site, [$snapshot]);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', $metric)->first();
        $this->assertNotNull($incident, 'Expected a major incident from 30d regression');
        $this->assertEquals(KpiRegressionSeverity::MAJOR->value, $incident->severity->value);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Multiple concurrent metrics for same site
    // ──────────────────────────────────────────────────────────────────────────

    public function test_analyses_multiple_metrics_independently(): void
    {
        $site = 'multi-metric.com';
        $source = KpiSource::GSC;
        $baseline = 1_000.0;

        // Seed history for two metrics.
        foreach (['impressions_28d', 'clicks_28d'] as $metric) {
            $this->seedSnapshots($site, $source, $metric, $baseline, days: 8);
        }

        $snapshots = [
            // impressions: -30% → major incident
            $this->makeSnapshot($site, $source, 'impressions_28d', $baseline * 0.70),
            // clicks: -3% → no incident
            $this->makeSnapshot($site, $source, 'clicks_28d', $baseline * 0.97),
        ];

        $this->detector->analyse($site, $snapshots);

        $this->assertDatabaseCount('business_kpi_incidents', 1);
        $this->assertDatabaseHas('business_kpi_incidents', ['metric' => 'impressions_28d']);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // position_28d dilution: worse average rank with stable clicks + more impressions
    // ──────────────────────────────────────────────────────────────────────────

    public function test_does_not_create_position_incident_when_clicks_hold_and_impressions_rise(): void
    {
        $site = 'diluted.com';
        $source = KpiSource::GSC;

        $this->seedSnapshots($site, $source, 'position_28d', 5.0, days: 8);
        $this->seedSnapshots($site, $source, 'clicks_28d', 1_000.0, days: 8);
        $this->seedSnapshots($site, $source, 'impressions_28d', 10_000.0, days: 8);

        $snapshots = [
            $this->makeSnapshot($site, $source, 'position_28d', 12.0),
            $this->makeSnapshot($site, $source, 'clicks_28d', 980.0),
            $this->makeSnapshot($site, $source, 'impressions_28d', 18_000.0),
        ];

        $this->detector->analyse($site, $snapshots);

        $this->assertDatabaseMissing('business_kpi_incidents', [
            'site' => $site,
            'metric' => 'position_28d',
        ]);
    }

    public function test_creates_position_incident_when_clicks_drop_with_the_rank(): void
    {
        $site = 'lost-rank.com';
        $source = KpiSource::GSC;

        $this->seedSnapshots($site, $source, 'position_28d', 5.0, days: 8);
        $this->seedSnapshots($site, $source, 'clicks_28d', 1_000.0, days: 8);
        $this->seedSnapshots($site, $source, 'impressions_28d', 10_000.0, days: 8);

        $snapshots = [
            $this->makeSnapshot($site, $source, 'position_28d', 12.0),
            $this->makeSnapshot($site, $source, 'clicks_28d', 700.0),
            $this->makeSnapshot($site, $source, 'impressions_28d', 18_000.0),
        ];

        $this->detector->analyse($site, $snapshots);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', 'position_28d')->first();
        $this->assertNotNull($incident);
        $this->assertNull($incident->resolved_at);
    }

    public function test_open_position_incident_still_resolves_when_rank_recovers(): void
    {
        $site = 'recovering-rank.com';
        $source = KpiSource::GSC;

        $this->seedSnapshots($site, $source, 'position_28d', 5.0, days: 8);
        $this->seedSnapshots($site, $source, 'clicks_28d', 1_000.0, days: 8);
        $this->seedSnapshots($site, $source, 'impressions_28d', 10_000.0, days: 8);

        $incident = BusinessKpiIncident::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => 'position_28d',
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => 5.0,
            'current_value' => 12.0,
            'delta_pct' => 140.0,
            'detected_at' => now()->subDays(2),
        ]);

        $this->detector->analyse($site, [
            $this->makeSnapshot($site, $source, 'position_28d', 5.1),
            $this->makeSnapshot($site, $source, 'clicks_28d', 1_000.0),
            $this->makeSnapshot($site, $source, 'impressions_28d', 10_000.0),
        ]);

        $incident->refresh();
        $this->assertNotNull($incident->resolved_at);
    }

    public function test_creates_position_incident_when_30d_clicks_drop_even_if_7d_looks_like_dilution(): void
    {
        $site = 'diluted-30d.com';
        $source = KpiSource::GSC;
        $now = now()->startOfSecond();
        $this->travelTo($now);

        // baseline() = avg(value) where captured_at >= now()-N days, current snapshot excluded.
        //
        // 20 days J-29…J-10 then 7 days J-7…J-1 (J-9 and J-8 left empty):
        //
        // position_28d
        //   J-29…J-10: 20 × 3.95 ; J-7…J-1: 7 × 8 ; current: 8
        //   7d  = (7 × 8) / 7 = 8
        //   30d = (20 × 3.95 + 7 × 8) / 27 = (79 + 56) / 27 = 5
        //   current 8 vs 7d 8 = 0% (no 7d incident)
        //   current 8 vs 30d 5 = +60% ≥ +40% → MAJOR on the 30d window
        //
        // clicks_28d
        //   J-29…J-10: 20 × 1105 ; J-7…J-1: 7 × 700 ; current: 700
        //   7d  = 700 (stable, within the 10% dilution drop)
        //   30d = (20 × 1105 + 7 × 700) / 27 = (22100 + 4900) / 27 = 1000
        //   current 700 vs 30d 1000 = −30% (beyond 10%)
        //
        // impressions_28d
        //   J-29…J-10: 20 × 10_000 ; J-7…J-1: 7 × 12_000 ; current: 15_000
        //   7d  = 12_000 ; 15_000 > 12_000
        //   30d = (200_000 + 84_000) / 27 ≈ 10_518.5 ; 15_000 > 10_518.5
        //
        // Dilution requires every window with a position baseline to hold clicks
        // AND rise impressions. The 30d clicks drop blocks it.

        for ($daysAgo = 29; $daysAgo >= 10; $daysAgo--) {
            $capturedAt = $now->copy()->subDays($daysAgo);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'position_28d',
                'value' => 3.95,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'clicks_28d',
                'value' => 1105.0,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'impressions_28d',
                'value' => 10_000.0,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
        }

        for ($daysAgo = 7; $daysAgo >= 1; $daysAgo--) {
            $capturedAt = $now->copy()->subDays($daysAgo);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'position_28d',
                'value' => 8.0,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'clicks_28d',
                'value' => 700.0,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'impressions_28d',
                'value' => 12_000.0,
                'period_days' => 28,
                'captured_at' => $capturedAt,
            ]);
        }

        $snapshots = [
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'position_28d',
                'value' => 8.0,
                'period_days' => 28,
                'captured_at' => $now,
            ]),
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'clicks_28d',
                'value' => 700.0,
                'period_days' => 28,
                'captured_at' => $now,
            ]),
            KpiSnapshot::create([
                'site' => $site,
                'source' => $source->value,
                'metric' => 'impressions_28d',
                'value' => 15_000.0,
                'period_days' => 28,
                'captured_at' => $now,
            ]),
        ];

        $this->detector->analyse($site, $snapshots);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', 'position_28d')->first();
        $this->assertNotNull($incident);
        $this->assertEquals(KpiRegressionSeverity::MAJOR->value, $incident->severity->value);
        $this->assertNull($incident->resolved_at);
    }
}
