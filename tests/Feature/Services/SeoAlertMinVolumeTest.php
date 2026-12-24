<?php

namespace Tests\Feature\Services;

use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use App\Services\WhatChangedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Minimum reference-period volume for SEO variation alerts
 * (monitoring.seo_alert_min_impressions / seo_alert_min_users).
 *
 * Real case: wexample.fr going from 1 to 10 impressions/day raised
 * "position 8.6 -> 26.4" and "-35 % users" off a handful of impressions.
 */
class SeoAlertMinVolumeTest extends TestCase
{
    use RefreshDatabase;

    private function snap(string $site, KpiSource $source, string $metric, float $value, int $daysAgo): void
    {
        KpiSnapshot::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
            'meta' => $metric === 'position_28d' ? ['position_source' => 'gsc_aggregate'] : null,
        ]);
    }

    private function team(string $host): Team
    {
        $team = Team::factory()->create();
        Monitor::factory()->create(['url' => 'https://'.$host, 'team_id' => $team->id]);

        return $team->load('monitors');
    }

    /** @param array<int, array<string,mixed>> $changes */
    private function metrics(array $changes): array
    {
        return array_column($changes, 'metric');
    }

    // ── WhatChangedService ───────────────────────────────────────────────────

    public function test_what_changed_ignores_position_and_users_swings_on_a_tiny_reference_period(): void
    {
        $site = 'tiny.example.fr';
        $team = $this->team($site);

        // Reference week: ~20 impressions / 28d, 100 users. This week: 60 impressions
        // (passes the old floor of 30 on the current week), position and users move a lot.
        $this->snap($site, KpiSource::GSC, 'impressions_28d', 20, 10);
        $this->snap($site, KpiSource::GSC, 'impressions_28d', 60, 2);
        $this->snap($site, KpiSource::GSC, 'position_28d', 8.6, 10);
        $this->snap($site, KpiSource::GSC, 'position_28d', 26.4, 2);
        $this->snap($site, KpiSource::GA4, 'users_28d', 150, 10);
        $this->snap($site, KpiSource::GA4, 'users_28d', 97, 2);

        $result = $this->app->make(WhatChangedService::class)->forTeam($team);

        $this->assertNotContains('position_28d', $this->metrics($result['changes']));
        $this->assertNotContains('users_28d', $this->metrics($result['changes']));
        $this->assertDatabaseMissing('insights', ['team_id' => $team->id, 'type' => InsightType::POSITION_CHANGE->value]);
    }

    public function test_what_changed_still_alerts_when_reference_period_meets_the_floors(): void
    {
        $site = 'big.example.fr';
        $team = $this->team($site);

        $this->snap($site, KpiSource::GSC, 'impressions_28d', 5000, 10);
        $this->snap($site, KpiSource::GSC, 'impressions_28d', 5000, 2);
        $this->snap($site, KpiSource::GSC, 'position_28d', 8.6, 10);
        $this->snap($site, KpiSource::GSC, 'position_28d', 26.4, 2);
        $this->snap($site, KpiSource::GA4, 'users_28d', 1000, 10);
        $this->snap($site, KpiSource::GA4, 'users_28d', 600, 2);

        $result = $this->app->make(WhatChangedService::class)->forTeam($team);

        $this->assertContains('position_28d', $this->metrics($result['changes']));
        $this->assertContains('users_28d', $this->metrics($result['changes']));
    }

    // ── KpiRegressionDetector ────────────────────────────────────────────────

    private function detector(): KpiRegressionDetector
    {
        $notification = Mockery::mock(NotificationService::class);
        $notification->shouldReceive('notifyBusinessKpi')->andReturn(null);
        $this->app->instance(NotificationService::class, $notification);

        return $this->app->make(KpiRegressionDetector::class);
    }

    private function seedHistory(string $site, KpiSource $source, string $metric, float $value): void
    {
        for ($i = 8; $i >= 1; $i--) {
            $this->snap($site, $source, $metric, $value, $i);
        }
    }

    public function test_kpi_regression_not_opened_for_position_or_users_when_reference_volume_is_tiny(): void
    {
        $site = 'tiny.example.fr';
        $this->seedHistory($site, KpiSource::GSC, 'impressions_28d', 30);
        $this->seedHistory($site, KpiSource::GSC, 'position_28d', 8.6);
        $this->seedHistory($site, KpiSource::GA4, 'users_28d', 120);

        $position = KpiSnapshot::create(['site' => $site, 'source' => 'gsc', 'metric' => 'position_28d', 'value' => 26.4, 'period_days' => 28, 'captured_at' => now(), 'meta' => ['position_source' => 'gsc_aggregate']]);
        $users = KpiSnapshot::create(['site' => $site, 'source' => 'ga4', 'metric' => 'users_28d', 'value' => 78, 'period_days' => 28, 'captured_at' => now()]);

        $this->detector()->analyse($site, [$position, $users]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $site)->count());
    }

    public function test_kpi_regression_still_opened_when_reference_volume_meets_the_floors(): void
    {
        $site = 'big.example.fr';
        $this->seedHistory($site, KpiSource::GSC, 'impressions_28d', 5000);
        $this->seedHistory($site, KpiSource::GSC, 'position_28d', 8.6);
        $this->seedHistory($site, KpiSource::GA4, 'users_28d', 1000);

        $position = KpiSnapshot::create(['site' => $site, 'source' => 'gsc', 'metric' => 'position_28d', 'value' => 26.4, 'period_days' => 28, 'captured_at' => now(), 'meta' => ['position_source' => 'gsc_aggregate']]);
        $users = KpiSnapshot::create(['site' => $site, 'source' => 'ga4', 'metric' => 'users_28d', 'value' => 600, 'period_days' => 28, 'captured_at' => now()]);

        $this->detector()->analyse($site, [$position, $users]);

        $this->assertSame(2, BusinessKpiIncident::where('site', $site)->count());
    }

    // ── Per-site overrides ───────────────────────────────────────────────────

    private function tinySiteSnapshots(string $site): void
    {
        $this->snap($site, KpiSource::GSC, 'impressions_28d', 20, 10);
        $this->snap($site, KpiSource::GSC, 'impressions_28d', 60, 2);
        $this->snap($site, KpiSource::GSC, 'position_28d', 8.6, 10);
        $this->snap($site, KpiSource::GSC, 'position_28d', 26.4, 2);
        $this->snap($site, KpiSource::GA4, 'users_28d', 150, 10);
        $this->snap($site, KpiSource::GA4, 'users_28d', 97, 2);
    }

    public function test_site_accessors_fall_back_to_config_and_prefer_the_override(): void
    {
        $site = Site::factory()->create();
        $this->assertSame(100.0, $site->seoAlertMinImpressions());
        $this->assertSame(200.0, $site->seoAlertMinUsers());

        $site->update(['seo_alert_min_impressions' => 5, 'seo_alert_min_users' => 0]);
        $this->assertSame(5.0, $site->fresh()->seoAlertMinImpressions());
        $this->assertSame(0.0, $site->fresh()->seoAlertMinUsers());
    }

    public function test_what_changed_honours_a_lower_per_site_floor(): void
    {
        // Isolate the per-site reference floor from the global position volume floor.
        config(['monitoring.what_changed.min_volume.position_28d' => 30]);

        $host = 'tiny.example.fr';
        $team = $this->team($host);
        Site::factory()->create([
            'team_id' => $team->id,
            'primary_domain' => $host,
            'domains' => [$host],
            'seo_alert_min_impressions' => 10,
            'seo_alert_min_users' => 100,
        ]);
        $this->tinySiteSnapshots($host);

        $result = $this->app->make(WhatChangedService::class)->forTeam($team);

        $this->assertContains('position_28d', $this->metrics($result['changes']));
        $this->assertContains('users_28d', $this->metrics($result['changes']));
    }

    public function test_what_changed_honours_a_higher_per_site_floor(): void
    {
        $host = 'big.example.fr';
        $team = $this->team($host);
        Site::factory()->create([
            'team_id' => $team->id,
            'primary_domain' => $host,
            'domains' => [$host],
            'seo_alert_min_impressions' => 10000,
            'seo_alert_min_users' => 5000,
        ]);
        $this->snap($host, KpiSource::GSC, 'impressions_28d', 5000, 10);
        $this->snap($host, KpiSource::GSC, 'impressions_28d', 5000, 2);
        $this->snap($host, KpiSource::GSC, 'position_28d', 8.6, 10);
        $this->snap($host, KpiSource::GSC, 'position_28d', 26.4, 2);
        $this->snap($host, KpiSource::GA4, 'users_28d', 1000, 10);
        $this->snap($host, KpiSource::GA4, 'users_28d', 600, 2);

        $result = $this->app->make(WhatChangedService::class)->forTeam($team);

        $this->assertNotContains('position_28d', $this->metrics($result['changes']));
        $this->assertNotContains('users_28d', $this->metrics($result['changes']));
    }

    public function test_what_changed_falls_back_to_config_when_site_has_no_override(): void
    {
        $host = 'tiny.example.fr';
        $team = $this->team($host);
        Site::factory()->create(['team_id' => $team->id, 'primary_domain' => $host, 'domains' => [$host]]);
        $this->tinySiteSnapshots($host);

        $result = $this->app->make(WhatChangedService::class)->forTeam($team);

        $this->assertNotContains('position_28d', $this->metrics($result['changes']));
        $this->assertNotContains('users_28d', $this->metrics($result['changes']));
    }

    public function test_kpi_regression_honours_a_lower_per_site_floor(): void
    {
        $host = 'tiny.example.fr';
        Site::factory()->create([
            'primary_domain' => $host,
            'domains' => [$host],
            'seo_alert_min_impressions' => 10,
            'seo_alert_min_users' => 50,
        ]);
        $this->seedHistory($host, KpiSource::GSC, 'impressions_28d', 30);
        $this->seedHistory($host, KpiSource::GSC, 'position_28d', 8.6);
        $this->seedHistory($host, KpiSource::GA4, 'users_28d', 120);

        $position = KpiSnapshot::create(['site' => $host, 'source' => 'gsc', 'metric' => 'position_28d', 'value' => 26.4, 'period_days' => 28, 'captured_at' => now(), 'meta' => ['position_source' => 'gsc_aggregate']]);
        $users = KpiSnapshot::create(['site' => $host, 'source' => 'ga4', 'metric' => 'users_28d', 'value' => 78, 'period_days' => 28, 'captured_at' => now()]);

        $this->detector()->analyse($host, [$position, $users]);

        $this->assertSame(2, BusinessKpiIncident::where('site', $host)->count());
    }

    public function test_kpi_regression_honours_a_higher_per_site_floor(): void
    {
        $host = 'big.example.fr';
        Site::factory()->create([
            'primary_domain' => $host,
            'domains' => [$host],
            'seo_alert_min_impressions' => 10000,
            'seo_alert_min_users' => 5000,
        ]);
        $this->seedHistory($host, KpiSource::GSC, 'impressions_28d', 5000);
        $this->seedHistory($host, KpiSource::GSC, 'position_28d', 8.6);
        $this->seedHistory($host, KpiSource::GA4, 'users_28d', 1000);

        $position = KpiSnapshot::create(['site' => $host, 'source' => 'gsc', 'metric' => 'position_28d', 'value' => 26.4, 'period_days' => 28, 'captured_at' => now(), 'meta' => ['position_source' => 'gsc_aggregate']]);
        $users = KpiSnapshot::create(['site' => $host, 'source' => 'ga4', 'metric' => 'users_28d', 'value' => 600, 'period_days' => 28, 'captured_at' => now()]);

        $this->detector()->analyse($host, [$position, $users]);

        $this->assertSame(0, BusinessKpiIncident::where('site', $host)->count());
    }
}
