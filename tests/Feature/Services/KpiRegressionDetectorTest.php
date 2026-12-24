<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Jobs\Notifications\SendBusinessKpiNotification;
use App\Models\BusinessKpiIncident;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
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
                'meta' => $this->metaFor($metric),
            ]);
        }
    }

    /** Positions are compared only with positions of the current method (GSC site position). */
    private function metaFor(string $metric): ?array
    {
        return $metric === 'position_28d' ? ['position_source' => 'gsc_aggregate'] : null;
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
            'meta' => $this->metaFor($metric),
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

    /** 30 days of history at $older (days 35 to 8), then a week at $recent. */
    private function seedTwoLevels(string $site, string $metric, float $older, float $recent): void
    {
        $meta = $metric === 'position_28d' ? ['position_source' => 'gsc_aggregate'] : null;

        for ($i = 35; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::GSC->value,
                'metric' => $metric,
                'value' => $i > 7 ? $older : $recent,
                'period_days' => 28,
                'captured_at' => now()->subDays($i),
                'meta' => $meta,
            ]);
        }
    }

    public function test_a_position_that_improved_on_the_week_is_no_regression_even_against_a_better_30d_average(): void
    {
        // Production false positive: 63.36 over the week, 60.11 now, but a 30-day
        // average far below (better) made the drop of the number a "major" regression.
        $site = 'improving-rank.com';
        $this->seedTwoLevels($site, 'position_28d', older: 30.0, recent: 63.3583);
        $this->seedTwoLevels($site, 'impressions_28d', older: 5_000.0, recent: 5_000.0); // above the alert volume floor

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_28d', 60.11)]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_a_position_that_rises_is_a_regression(): void
    {
        $site = 'worsening-rank.com';
        $this->seedTwoLevels($site, 'position_28d', older: 60.11, recent: 60.11);
        $this->seedTwoLevels($site, 'impressions_28d', older: 5_000.0, recent: 5_000.0); // above the alert volume floor

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_28d', 70.0)]);

        $incident = BusinessKpiIncident::where('site', $site)->where('metric', 'position_28d')->first();
        $this->assertNotNull($incident);
        $this->assertGreaterThan(0, (float) $incident->delta_pct);
    }

    public function test_the_cleaned_position_never_raises_an_incident_in_either_direction(): void
    {
        // position_clean_28d is display only; lower is better for it too.
        $site = 'clean-rank.com';
        $this->seedTwoLevels($site, 'position_clean_28d', older: 30.0, recent: 63.3583);

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_clean_28d', 60.11)]);
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_clean_28d', 90.0)]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_a_ttfb_that_improved_on_the_week_is_no_regression_against_a_better_30d_average(): void
    {
        $site = 'faster.com';

        for ($i = 35; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::TTFB->value,
                'metric' => 'ttfb_p50_ms',
                'value' => $i > 7 ? 100.0 : 900.0,
                'period_days' => 1,
                'captured_at' => now()->subDays($i),
            ]);
        }

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 600.0)]);
        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::TTFB, 'ttfb_p50_ms', 600.0)]);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_higher_is_better_metrics_keep_their_direction(): void
    {
        $dropped = 'less-clicks.com';
        $this->seedTwoLevels($dropped, 'clicks_28d', older: 1000.0, recent: 1000.0);
        $this->detector->analyse($dropped, [$this->makeSnapshot($dropped, KpiSource::GSC, 'clicks_28d', 700.0)]);

        $this->assertSame(1, BusinessKpiIncident::where('site', $dropped)->where('metric', 'clicks_28d')->count());

        $grew = 'more-clicks.com';
        $this->seedTwoLevels($grew, 'clicks_28d', older: 1000.0, recent: 1000.0);
        $this->detector->analyse($grew, [$this->makeSnapshot($grew, KpiSource::GSC, 'clicks_28d', 1500.0)]);

        $this->assertDatabaseMissing('business_kpi_incidents', ['site' => $grew]);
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
                'meta' => ['position_source' => 'gsc_aggregate'],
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
                'meta' => ['position_source' => 'gsc_aggregate'],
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
                'meta' => ['position_source' => 'gsc_aggregate'],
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

    public function test_position_is_not_compared_with_snapshots_of_the_former_method(): void
    {
        $site = 'switch.example.com';

        // Ten days of the former filtered-pool position (no position_source, or a legacy one).
        for ($i = 10; $i >= 1; $i--) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::GSC->value,
                'metric' => 'position_28d',
                'value' => 8.0,
                'period_days' => 28,
                'captured_at' => now()->subDays($i),
                'meta' => $i % 2 === 0 ? null : ['position_source' => 'weighted_filtered'],
            ]);
        }

        // First collection after the switch: the GSC site position, far above that history.
        $first = $this->makeSnapshot($site, KpiSource::GSC, 'position_28d', 22.0);
        $this->detector->analyse($site, [$first]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    public function test_position_is_compared_once_snapshots_of_the_current_method_exist(): void
    {
        $site = 'after.example.com';
        $this->seedSnapshots($site, KpiSource::GSC, 'position_28d', 8.0);
        $this->seedSnapshots($site, KpiSource::GSC, 'clicks_28d', 100);
        $this->seedSnapshots($site, KpiSource::GSC, 'impressions_28d', 5000);

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_28d', 30.0)]);

        $this->assertSame(1, BusinessKpiIncident::where('site', $site)->where('metric', 'position_28d')->count());
    }

    public function test_the_cleaned_position_is_recorded_for_display_only(): void
    {
        $site = 'clean.example.com';
        $this->seedSnapshots($site, KpiSource::GSC, 'position_clean_28d', 8.0);

        $this->detector->analyse($site, [$this->makeSnapshot($site, KpiSource::GSC, 'position_clean_28d', 60.0)]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    // ──────────────────────────────────────────────────────────────────────────
    // One event, one alert (TrendAlertDeduplicator)
    // ──────────────────────────────────────────────────────────────────────────

    /** A site whose team has a webhook, analysed with the real NotificationService. */
    private function siteWithWebhook(string $host = 'example.com', ?Team $team = null): Site
    {
        Queue::fake();
        $this->app->forgetInstance(NotificationService::class);
        $this->detector = app(KpiRegressionDetector::class);

        $team ??= Team::factory()->create();
        NotificationChannel::factory()->webhook()->create(['team_id' => $team->id, 'is_active' => true]);

        return Site::factory()->create(['team_id' => $team->id, 'primary_domain' => $host, 'domains' => [$host]]);
    }

    /** History at $baseline, then the metric collected and analysed now at $current. */
    private function collect(Site $site, KpiSource $source, string $metric, float $baseline, float $current): void
    {
        $this->seedSnapshots($site->primary_domain, $source, $metric, $baseline, days: 6);
        $snapshot = $this->makeSnapshot($site->primary_domain, $source, $metric, $current);
        KpiSnapshot::where('site', $site->primary_domain)->whereNull('site_id')->update(['site_id' => $site->id]);

        $this->detector->analyse($site->primary_domain, [$snapshot->fresh()], $site->team_id);
    }

    /** @return list<string> */
    private function sentMetrics(): array
    {
        return Queue::pushed(SendBusinessKpiNotification::class)
            ->map(fn (SendBusinessKpiNotification $job): string => $job->incident->metric)->all();
    }

    /** @param  array<string, mixed>  $attributes */
    private function sentClicksInsight(Site $site, array $attributes = []): Insight
    {
        return Insight::factory()->create([
            'team_id' => $site->team_id,
            'site' => $site->primary_domain,
            'site_id' => $site->id,
            'type' => InsightType::TRAFFIC_CHANGE->value,
            'severity' => InsightSeverity::WARNING->value,
            'payload' => ['metric' => 'clicks_28d', 'source' => 'gsc', 'direction' => 'decline'],
            'notified_at' => now()->subDays(3),
            ...$attributes,
        ]);
    }

    public function test_the_same_audience_drop_opens_three_incidents_and_sends_one_webhook(): void
    {
        $site = $this->siteWithWebhook();

        $this->collect($site, KpiSource::GA4, 'users_28d', 3000, 1500);
        $this->collect($site, KpiSource::GA4, 'sessions_28d', 4000, 2000);
        $this->collect($site, KpiSource::GA4, 'pageviews_28d', 9000, 4000);

        $this->assertSame(['users_28d'], $this->sentMetrics());
        $this->assertSame(3, BusinessKpiIncident::active()->where('site_id', $site->id)->count());
        $this->assertSame(1, BusinessKpiIncident::whereNotNull('notification_sent_at')->count());

        // The drop goes on the next day: nothing more is sent.
        $this->travel(1)->days();
        $this->collect($site, KpiSource::GA4, 'sessions_28d', 4000, 1900);
        $this->assertCount(1, $this->sentMetrics());
    }

    public function test_a_major_regression_is_sent_after_a_minor_one(): void
    {
        config(['monitoring.kpi.minor_alerts_to_webhooks' => true]);
        $site = $this->siteWithWebhook();
        $this->seedSnapshots($site->primary_domain, KpiSource::GSC, 'impressions_28d', 5000, days: 6);

        $this->collect($site, KpiSource::GSC, 'clicks_28d', 1000, 850); // minor, sent
        $this->collect($site, KpiSource::GSC, 'ctr_28d', 10, 8.5);      // minor, repeats the first
        $this->collect($site, KpiSource::GSC, 'position_28d', 10, 20);  // major

        $this->assertSame(['clicks_28d', 'position_28d'], $this->sentMetrics());
    }

    public function test_a_minor_regression_kept_out_of_webhooks_does_not_silence_a_major_one(): void
    {
        config(['monitoring.kpi.minor_alerts_to_webhooks' => false]);
        $site = $this->siteWithWebhook();
        // The minor one does reach Slack: it is marked as sent.
        NotificationChannel::factory()->slack()->create(['team_id' => $site->team_id, 'is_active' => true]);

        $this->collect($site, KpiSource::GA4, 'users_28d', 3000, 2550);
        $this->collect($site, KpiSource::GA4, 'sessions_28d', 4000, 2000);

        // Slack for the minor one, Slack and the webhook for the major one.
        $this->assertSame(['users_28d', 'sessions_28d', 'sessions_28d'], $this->sentMetrics());
    }

    public function test_an_insight_already_sent_silences_the_kpi_webhook(): void
    {
        $site = $this->siteWithWebhook();
        $this->sentClicksInsight($site);

        $this->collect($site, KpiSource::GSC, 'impressions_28d', 5000, 2000);

        $this->assertSame([], $this->sentMetrics());
        $incident = BusinessKpiIncident::active()->where('site_id', $site->id)->sole();
        $this->assertNull($incident->notification_sent_at);
    }

    /** @param  array<string, mixed>  $insight */
    #[DataProvider('insightsThatSilenceNothing')]
    public function test_an_insight_closed_old_unsent_or_of_another_event_does_not_silence_the_kpi_webhook(array $insight, int $daysAgo = 3): void
    {
        $site = $this->siteWithWebhook();
        $this->sentClicksInsight($site, ['notified_at' => now()->subDays($daysAgo), ...$insight]);

        $this->collect($site, KpiSource::GSC, 'impressions_28d', 5000, 2000);

        $this->assertSame(['impressions_28d'], $this->sentMetrics());
    }

    /** @return array<string, array{0: array<string, mixed>, 1?: int}> */
    public static function insightsThatSilenceNothing(): array
    {
        return [
            'acknowledged' => [['acknowledged_at' => '2026-12-01 00:00:00']],
            'sent 29 days ago' => [[], 29],
            'never sent' => [['notified_at' => null]],
            'a rise' => [['payload' => ['metric' => 'clicks_28d', 'source' => 'gsc', 'direction' => 'improvement']]],
            'users' => [['payload' => ['metric' => 'users_28d', 'source' => 'ga4', 'direction' => 'decline']]],
            // Synced /monitor findings are stamped notified_at at creation, Up never sends them.
            'synced monitor finding' => [['type' => 'monitor_finding', 'source' => 'monitor', 'fingerprint' => 'example|gsc_clicks_drop', 'payload' => ['code' => 'gsc_clicks_drop']]],
        ];
    }

    public function test_the_alerts_of_another_team_on_the_same_hostname_silence_nothing(): void
    {
        $otherSite = $this->siteWithWebhook('shared.example.com');
        $this->sentClicksInsight($otherSite);
        $this->sentClicksInsight($otherSite, ['site_id' => null]);
        $site = $this->siteWithWebhook('shared.example.com');

        $this->collect($site, KpiSource::GSC, 'clicks_28d', 1000, 400);

        $this->assertSame(['clicks_28d'], $this->sentMetrics());
    }

    public function test_a_new_regression_is_sent_once_the_original_incident_is_resolved(): void
    {
        $site = $this->siteWithWebhook();
        $this->collect($site, KpiSource::GA4, 'users_28d', 3000, 1500);
        BusinessKpiIncident::sole()->resolve();

        $this->collect($site, KpiSource::GA4, 'sessions_28d', 4000, 2000);

        $this->assertSame(['users_28d', 'sessions_28d'], $this->sentMetrics());
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Bing: same reference volume floor as GSC
    // ──────────────────────────────────────────────────────────────────────────

    public function test_bing_metrics_on_a_tiny_reference_volume_open_no_incident(): void
    {
        $tiny = $this->siteWithWebhook('tiny.example.com');
        $this->collect($tiny, KpiSource::BING, 'bing_impressions_28d', 1, 0);

        $small = $this->siteWithWebhook('small.example.com');
        $this->seedSnapshots('small.example.com', KpiSource::BING, 'bing_impressions_28d', 41, days: 6);
        $this->collect($small, KpiSource::BING, 'bing_ctr_28d', 7.3, 5);
        $this->collect($small, KpiSource::BING, 'bing_clicks_28d', 3, 2);

        // No impressions at all: a rate has no evidence of volume.
        $unknown = $this->siteWithWebhook('unknown.example.com');
        $this->collect($unknown, KpiSource::BING, 'bing_ctr_28d', 7.3, 3);

        $this->assertSame(0, BusinessKpiIncident::count());
    }

    public function test_a_real_bing_drop_still_opens_an_incident(): void
    {
        $site = $this->siteWithWebhook();
        $this->collect($site, KpiSource::BING, 'bing_impressions_28d', 2067, 900);

        $this->assertSame(['bing_impressions_28d'], $this->sentMetrics());
        $this->assertSame(1, BusinessKpiIncident::active()->where('source', 'bing')->count());
    }

    public function test_the_bing_floor_honours_the_site_override(): void
    {
        $site = $this->siteWithWebhook();
        $site->update(['seo_alert_min_impressions' => 10]);
        $this->collect($site, KpiSource::BING, 'bing_impressions_28d', 41, 10);

        $this->assertSame(1, BusinessKpiIncident::count());
    }

    public function test_a_few_clicks_less_are_not_a_regression(): void
    {
        $site = $this->siteWithWebhook();
        $this->seedSnapshots('example.com', KpiSource::BING, 'bing_impressions_28d', 409, days: 6);

        // radiank.com, 16/12: 4 clicks became 3.
        $this->collect($site, KpiSource::BING, 'bing_clicks_28d', 4, 3);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
    }

    public function test_robots_leaving_the_window_open_no_audience_incident(): void
    {
        // jokes.example, 19/12: users -70 %, engaged sessions +24 %.
        $site = $this->siteWithWebhook();
        $this->engagement($site, sessions: [7895, 2382], rate: [14.44, 59.28]);

        $this->collect($site, KpiSource::GA4, 'users_28d', 7348, 2097);

        $this->assertDatabaseCount('business_kpi_incidents', 0);
        $this->assertSame([], $this->sentMetrics());
    }

    public function test_an_audience_drop_is_sent_when_the_engaged_sessions_fall_too(): void
    {
        $site = $this->siteWithWebhook();
        $this->engagement($site, sessions: [7895, 2382], rate: [50, 60]);

        $this->collect($site, KpiSource::GA4, 'users_28d', 7348, 2097);

        $this->assertSame(['users_28d'], $this->sentMetrics());
    }

    /**
     * @param  array{float|int, float|int}  $sessions  Baseline, then latest.
     * @param  array{float|int, float|int}  $rate
     */
    private function engagement(Site $site, array $sessions, array $rate): void
    {
        foreach (['sessions_28d' => $sessions, 'engagement_rate_28d' => $rate] as $metric => [$before, $now]) {
            $this->seedSnapshots($site->primary_domain, KpiSource::GA4, $metric, $before, days: 6);
            $this->makeSnapshot($site->primary_domain, KpiSource::GA4, $metric, $now);
        }
    }
}
