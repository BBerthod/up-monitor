<?php

namespace Tests\Feature\Jobs;

use App\Enums\MonitorType;
use App\Enums\SiteTrackingStatus;
use App\Jobs\CollectSeoDaily;
use App\Jobs\CollectSeoDetails;
use App\Jobs\DispatchKpiCollection;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorLighthouseScore;
use App\Models\Site;
use App\Models\Team;
use App\Services\HealthScoreService;
use App\Services\KpiCollector;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

class DispatchKpiCollectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Suppress notifications.
        $notificationMock = Mockery::mock(NotificationService::class);
        $notificationMock->shouldReceive('notifyBusinessKpi')->andReturn(null);
        $this->app->instance(NotificationService::class, $notificationMock);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Fallback path: monitors without a Site (site_id IS NULL)
    // ──────────────────────────────────────────────────────────────────────────

    public function test_collects_ttfb_for_orphan_http_monitors(): void
    {
        // Monitor has no site_id → it takes the fallback path (TTFB only).
        $team = Team::factory()->create();

        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://example.com',
            'is_active' => true,
            'site_id' => null,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')
            ->with('https://example.com')
            ->andReturn('example.com');
        // collectForSite must NOT be called — no Site record exists.
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')
            ->once()
            ->andReturn([
                KpiSnapshot::factory()->create([
                    'site' => 'example.com',
                    'source' => 'ttfb',
                    'metric' => 'ttfb_p95_ms',
                    'value' => 350.0,
                    'captured_at' => now(),
                ]),
            ]);

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $this->assertDatabaseHas('kpi_snapshots', [
            'site' => 'example.com',
            'metric' => 'ttfb_p95_ms',
        ]);
    }

    public function test_skips_inactive_monitors(): void
    {
        $team = Team::factory()->create();

        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://inactive.example.com',
            'is_active' => false,
            'site_id' => null,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        // The fallback query filters active() — inactive monitors must not be
        // processed.
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturn('inactive.example.com');

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $this->assertDatabaseCount('kpi_snapshots', 0);
    }

    public function test_skips_non_http_monitors(): void
    {
        $team = Team::factory()->create();

        Monitor::factory()->ping()->for($team)->create([
            'is_active' => true,
            'site_id' => null,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        // The fallback query filters type=http — ping monitors must not be
        // processed.
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturn('192.168.1.1');

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $this->assertDatabaseCount('kpi_snapshots', 0);
    }

    public function test_continues_on_per_monitor_failure(): void
    {
        $team = Team::factory()->create();

        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://failing.example.com',
            'is_active' => true,
            'site_id' => null,
        ]);

        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://ok.example.com',
            'is_active' => true,
            'site_id' => null,
        ]);

        $callCount = 0;
        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => parse_url($url, PHP_URL_HOST),
        );
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->twice()->andReturnUsing(
            function () use (&$callCount): array {
                $callCount++;
                if ($callCount === 1) {
                    throw new \RuntimeException('Network error');
                }

                return [
                    KpiSnapshot::factory()->create([
                        'site' => 'ok.example.com',
                        'source' => 'ttfb',
                        'metric' => 'ttfb_p95_ms',
                        'value' => 200.0,
                        'captured_at' => now(),
                    ]),
                ];
            }
        );

        $this->app->instance(KpiCollector::class, $collectorMock);

        // Should not throw — failure on one monitor must not abort the batch.
        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        // The second monitor's snapshot was created.
        $this->assertDatabaseHas('kpi_snapshots', ['site' => 'ok.example.com']);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Primary path: Sites
    // ──────────────────────────────────────────────────────────────────────────

    public function test_iterates_active_sites_for_primary_path(): void
    {
        Bus::fake([CollectSeoDaily::class, CollectSeoDetails::class]);

        // Two active Sites — the job must call collectForSite for each.
        $team = Team::factory()->create();
        $siteA = Site::factory()->for($team)->withSeo()->create([
            'primary_domain' => 'alpha.example.com',
            'is_active' => true,
        ]);
        $siteB = Site::factory()->for($team)->withSeo()->create([
            'primary_domain' => 'beta.example.com',
            'is_active' => true,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        // siteNameFromUrl is called to derive the detector key for each site.
        $collectorMock->shouldReceive('siteNameFromUrl')
            ->andReturnUsing(fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'));

        $collectorMock->shouldReceive('collectForSite')
            ->twice()
            ->andReturn([]);

        // No orphan monitors → fallback path collectForMonitor never called.
        $collectorMock->shouldReceive('collectForMonitor')->never();

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );
    }

    public function test_dispatches_the_daily_series_job_for_active_sites_only(): void
    {
        Bus::fake([CollectSeoDaily::class, CollectSeoDetails::class]);

        $active = Site::factory()->create(['is_active' => true]);
        Site::factory()->create(['is_active' => false]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('collectForSite')->andReturn([]);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturn('example.com');

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        Bus::assertDispatchedTimes(CollectSeoDaily::class, 1);
        Bus::assertDispatched(CollectSeoDaily::class, fn (CollectSeoDaily $job) => $job->site->is($active) && $job->queue === 'default');
        // The heavy reads run in their own job so they cannot take the daily series down.
        Bus::assertDispatchedTimes(CollectSeoDetails::class, 1);
        Bus::assertDispatched(CollectSeoDetails::class, fn (CollectSeoDetails $job) => $job->site->is($active) && $job->queue === 'default');
    }

    public function test_skips_inactive_sites(): void
    {
        $team = Team::factory()->create();
        Site::factory()->for($team)->create([
            'primary_domain' => 'inactive.example.com',
            'is_active' => false,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturn('inactive.example.com');

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $this->assertDatabaseCount('kpi_snapshots', 0);
    }

    public function test_skips_paused_and_dropped_sites(): void
    {
        $team = Team::factory()->create();
        Site::factory()->for($team)->create([
            'primary_domain' => 'paused.example.com',
            'tracking_status' => SiteTrackingStatus::PAUSED,
        ]);
        Site::factory()->for($team)->create([
            'primary_domain' => 'dropped.example.com',
            'tracking_status' => SiteTrackingStatus::DROPPED,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturn('paused.example.com');

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $this->assertDatabaseCount('kpi_snapshots', 0);
    }

    public function test_continues_on_per_site_failure(): void
    {
        $team = Team::factory()->create();
        Site::factory()->for($team)->create([
            'primary_domain' => 'failing.example.com',
            'is_active' => true,
        ]);
        Site::factory()->for($team)->create([
            'primary_domain' => 'ok.example.com',
            'is_active' => true,
        ]);

        $callCount = 0;
        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'),
        );
        $collectorMock->shouldReceive('collectForSite')->twice()->andReturnUsing(
            function () use (&$callCount): array {
                $callCount++;
                if ($callCount === 1) {
                    throw new \RuntimeException('API error');
                }

                return [];
            }
        );
        $collectorMock->shouldReceive('collectForMonitor')->never();

        $this->app->instance(KpiCollector::class, $collectorMock);

        // Must not throw — one site failing must not abort the rest.
        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );
    }

    public function test_monitors_with_site_id_not_processed_by_fallback(): void
    {
        // A monitor linked to a Site must NOT be picked up by the fallback path
        // (it is already covered by collectForSite in the primary path).
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create([
            'primary_domain' => 'linked.example.com',
            'is_active' => true,
        ]);
        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://linked.example.com',
            'is_active' => true,
            'site_id' => $site->id,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'),
        );
        // Primary path: one Site → collectForSite called once.
        $collectorMock->shouldReceive('collectForSite')->once()->andReturn([]);
        // Fallback path must NOT process the linked monitor.
        $collectorMock->shouldReceive('collectForMonitor')->never();

        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );
    }

    public function test_health_snapshot_stores_formula_version(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create([
            'primary_domain' => 'versioned.example.com',
            'is_active' => true,
        ]);
        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://versioned.example.com',
            'is_active' => true,
            'site_id' => $site->id,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'),
        );
        // A non-empty collection is what lets the job reach the health score.
        $collectorMock->shouldReceive('collectForSite')->once()->andReturn([
            KpiSnapshot::factory()->create([
                'site' => 'versioned.example.com',
                'source' => 'gsc',
                'metric' => 'clicks_28d',
                'value' => 10.0,
                'captured_at' => now(),
            ]),
        ]);
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $snapshot = KpiSnapshot::where('metric', 'health_score')->firstOrFail();

        $this->assertSame(HealthScoreService::FORMULA_VERSION, $snapshot->meta['formula']);
        $this->assertSame(3, $snapshot->meta['formula']);
        $this->assertArrayHasKey('grade', $snapshot->meta);
    }

    public function test_site_health_score_comes_from_the_monitor_with_the_smallest_id(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create([
            'primary_domain' => 'twomonitors.example.com',
            'is_active' => true,
        ]);
        // Without an ordering Postgres walks the unique (team_id, normalized_url) index: the larger id
        // gets the URL that sorts first, so an unordered query returns it instead of the smallest id.
        $second = Monitor::factory()->for($team)->create([
            'id' => 2000,
            'type' => MonitorType::HTTP,
            'url' => 'https://twomonitors.example.com',
            'is_active' => true,
            'site_id' => $site->id,
        ]);
        $first = Monitor::factory()->for($team)->create([
            'id' => 1000,
            'type' => MonitorType::HTTP,
            'url' => 'https://twomonitors.example.com/go/',
            'is_active' => true,
            'site_id' => $site->id,
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $first->id, 'performance' => 100, 'benchmark_index' => 1300, 'scored_at' => now()->subHour(),
        ]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $second->id, 'performance' => 0, 'benchmark_index' => 1300, 'scored_at' => now()->subHour(),
        ]);
        // Rewriting the first row too: updating must not change the representative.
        $first->touch();

        $service = app(HealthScoreService::class);
        $expected = $service->scoreForMonitor($first)['score'];
        $this->assertNotEquals($expected, $service->scoreForMonitor($second)['score']);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'),
        );
        $collectorMock->shouldReceive('collectForSite')->once()->andReturn([
            KpiSnapshot::factory()->create([
                'site' => 'twomonitors.example.com',
                'source' => 'gsc',
                'metric' => 'clicks_28d',
                'value' => 10.0,
                'captured_at' => now(),
            ]),
        ]);
        $collectorMock->shouldReceive('collectForMonitor')->never();
        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            $service,
        );

        $snapshot = KpiSnapshot::where('metric', 'health_score')->firstOrFail();

        $this->assertEquals($expected, $snapshot->value);
    }

    public function test_fallback_health_snapshot_stores_formula_version(): void
    {
        $team = Team::factory()->create();
        Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => 'https://orphan.example.com',
            'is_active' => true,
            'site_id' => null,
        ]);

        $collectorMock = Mockery::mock(KpiCollector::class);
        $collectorMock->shouldReceive('siteNameFromUrl')->andReturnUsing(
            fn (string $url) => ltrim(parse_url($url, PHP_URL_HOST) ?? $url, 'www.'),
        );
        $collectorMock->shouldReceive('collectForSite')->never();
        $collectorMock->shouldReceive('collectForMonitor')->once()->andReturn([
            KpiSnapshot::factory()->create([
                'site' => 'orphan.example.com',
                'source' => 'ttfb',
                'metric' => 'ttfb_p95_ms',
                'value' => 350.0,
                'captured_at' => now(),
            ]),
        ]);
        $this->app->instance(KpiCollector::class, $collectorMock);

        (new DispatchKpiCollection)->handle(
            $collectorMock,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );

        $snapshot = KpiSnapshot::where('metric', 'health_score')->firstOrFail();

        $this->assertSame('orphan.example.com', $snapshot->site);
        $this->assertSame(HealthScoreService::FORMULA_VERSION, $snapshot->meta['formula']);
        $this->assertArrayHasKey('grade', $snapshot->meta);
    }
}
