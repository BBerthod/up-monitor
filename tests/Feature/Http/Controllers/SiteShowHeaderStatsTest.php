<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\CheckStatus;
use App\Enums\InsightSeverity;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\SiteCockpitService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Header stats props on Sites/Show: 30-day merged uptime strip, 24h hourly
 * response-time series, and open alert counts per severity bucket.
 */
class SiteShowHeaderStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    /**
     * @return array{0: Team, 1: Site}
     */
    private function actingUserAndSite(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id, 'role' => 'member']);
        $this->actingAs($user);
        $site = Site::factory()->for($team)->create([
            'alias' => 'alpha',
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
        ]);

        return [$team, $site];
    }

    public function test_show_merges_30_day_availability_and_24h_response_series(): void
    {
        $this->travelTo('2026-11-14 14:30:00');
        [$team, $site] = $this->actingUserAndSite();

        $monitorUp = Monitor::factory()->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
            'is_active' => true,
        ]);
        $monitorDown = Monitor::factory()->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
            'is_active' => true,
        ]);
        $monitorInactive = Monitor::factory()->inactive()->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);

        // Day index 28 (2026-11-13): one active monitor is up, another is down -> merged status is 'down'.
        MonitorCheck::factory()->create([
            'monitor_id' => $monitorUp->id,
            'status' => CheckStatus::UP,
            'response_time_ms' => 120,
            'checked_at' => '2026-11-13 10:00:00',
        ]);
        MonitorCheck::factory()->down()->create([
            'monitor_id' => $monitorDown->id,
            'checked_at' => '2026-11-13 10:05:00',
        ]);

        // Hour bucket index 21 (12:00): checks of 100 ms and 300 ms -> average 200 ms.
        MonitorCheck::factory()->create([
            'monitor_id' => $monitorUp->id,
            'status' => CheckStatus::UP,
            'response_time_ms' => 100,
            'checked_at' => '2026-11-14 12:10:00',
        ]);
        MonitorCheck::factory()->create([
            'monitor_id' => $monitorDown->id,
            'status' => CheckStatus::UP,
            'response_time_ms' => 300,
            'checked_at' => '2026-11-14 12:40:00',
        ]);
        // Hour bucket index 22 (13:00): 180 ms; current hour (14:00, index 23) has no active checks.
        MonitorCheck::factory()->create([
            'monitor_id' => $monitorUp->id,
            'status' => CheckStatus::UP,
            'response_time_ms' => 180,
            'checked_at' => '2026-11-14 13:15:00',
        ]);

        // Inactive monitor check in the current hour must be ignored.
        MonitorCheck::factory()->create([
            'monitor_id' => $monitorInactive->id,
            'status' => CheckStatus::UP,
            'response_time_ms' => 999,
            'checked_at' => '2026-11-14 14:05:00',
        ]);

        Cache::forget(SiteCockpitService::cacheKey($site->id));

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('cockpit.availability.days', 30)
                ->where('cockpit.availability.days.28.date', '2026-11-13')
                ->where('cockpit.availability.days.28.status', 'down')
                ->where('cockpit.availability.days.28.uptime', fn ($v) => (float) $v === 0.0)
                ->has('cockpit.availability.response_24h.series', 24)
                ->where('cockpit.availability.response_24h.series.21', 200)
                ->where('cockpit.availability.response_24h.series.22', 180)
                ->where('cockpit.availability.response_24h.series.23', null)
                ->where('cockpit.availability.response_24h.current_ms', 180));
    }

    public function test_show_returns_empty_availability_series_without_monitors(): void
    {
        [, $site] = $this->actingUserAndSite();

        Cache::forget(SiteCockpitService::cacheKey($site->id));

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cockpit.availability.days', [])
                ->where('cockpit.availability.response_24h', [
                    'current_ms' => null,
                    'series' => [],
                ])
                ->where('openAlertCounts', [
                    'critical' => 0,
                    'warning' => 0,
                    'info' => 0,
                    'total' => 0,
                ]));
    }

    public function test_show_exposes_open_alert_counts_excluding_acknowledged_snoozed_and_other_sites(): void
    {
        [$team, $site] = $this->actingUserAndSite();
        $otherSite = Site::factory()->for($team)->create([
            'alias' => 'beta',
            'primary_domain' => 'beta.example.com',
            'domains' => ['beta.example.com'],
        ]);

        // Open insights for this site: 2 critical, 1 warning, 1 info, 1 opportunity (counted as info).
        Insight::factory()->count(2)->unacknowledged()->withSeverity(InsightSeverity::CRITICAL)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        Insight::factory()->unacknowledged()->withSeverity(InsightSeverity::WARNING)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        Insight::factory()->unacknowledged()->withSeverity(InsightSeverity::INFO)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        Insight::factory()->unacknowledged()->withSeverity(InsightSeverity::OPPORTUNITY)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);

        // Excluded: acknowledged, snoozed, and other site's insight.
        Insight::factory()->acknowledged()->withSeverity(InsightSeverity::CRITICAL)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        Insight::factory()->unacknowledged()->snoozed()->withSeverity(InsightSeverity::WARNING)->create([
            'team_id' => $team->id,
            'site_id' => $site->id,
        ]);
        Insight::factory()->unacknowledged()->withSeverity(InsightSeverity::CRITICAL)->create([
            'team_id' => $team->id,
            'site_id' => $otherSite->id,
        ]);

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('openAlertCounts', [
                    'critical' => 2,
                    'warning' => 1,
                    'info' => 2,
                    'total' => 5,
                ]));
    }
}
