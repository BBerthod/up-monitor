<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MonitorShowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Monitor $monitor;

    protected function setUp(): void
    {
        parent::setUp();

        $team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $team->id]);
        $this->monitor = Monitor::factory()->for($team)->create();
    }

    public function test_paginated_incidents_carry_severity_and_notes(): void
    {
        MonitorIncident::factory()->resolved()->create([
            'monitor_id' => $this->monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'severity' => IncidentSeverity::MAJOR,
            'notes' => 'Upstream CDN outage.',
        ]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Monitors/Show')
                ->where('incidents.data.0.severity', 'major')
                ->where('incidents.data.0.notes', 'Upstream CDN outage.')
            );
    }

    public function test_incident_pagination_keys_are_flat(): void
    {
        MonitorIncident::factory()->count(16)->resolved()->create(['monitor_id' => $this->monitor->id]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertInertia(fn (Assert $page) => $page
                ->has('incidents.data', 15)
                ->where('incidents.current_page', 1)
                ->where('incidents.last_page', 2)
                ->where('incidents.total', 16)
                ->missing('incidents.meta')
            );
    }

    public function test_heatmap_covers_the_check_retention_window_only(): void
    {
        config(['monitoring.checks_retention_days' => 90]);
        MonitorCheck::factory()->create(['monitor_id' => $this->monitor->id, 'checked_at' => now()->subDays(10)]);
        MonitorCheck::factory()->create(['monitor_id' => $this->monitor->id, 'checked_at' => now()->subDays(200)]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertInertia(fn (Assert $page) => $page
                ->where('heatmapDays', 90)
                ->has('heatmapData', 1)
            );
    }

    public function test_last_checked_at_is_the_most_recent_check(): void
    {
        MonitorCheck::factory()->create(['monitor_id' => $this->monitor->id, 'checked_at' => now()->subHours(2)]);
        $latest = MonitorCheck::factory()->create(['monitor_id' => $this->monitor->id, 'checked_at' => now()->subMinutes(3)]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertInertia(fn (Assert $page) => $page
                ->where('lastCheckedAt', $latest->checked_at->toIso8601String())
            );
    }

    public function test_timeline_prop_carries_the_90_day_daily_breakdown(): void
    {
        MonitorCheck::factory()->create(['monitor_id' => $this->monitor->id, 'status' => 'up', 'checked_at' => now()->subDay()]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertInertia(fn (Assert $page) => $page
                ->has('timeline.days', 90)
                ->has('timeline.uptime_90d')
                ->has('timeline.uptime_30d')
            );
    }

    public function test_active_incident_carries_a_human_readable_cause_label(): void
    {
        MonitorIncident::factory()->create([
            'monitor_id' => $this->monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'resolved_at' => null,
        ]);

        $this->actingAs($this->user)
            ->get(route('monitors.show', $this->monitor))
            ->assertInertia(fn (Assert $page) => $page
                ->where('incidentStats.active_incident.cause_label', 'Response timeout')
            );
    }

    public function test_seven_day_chart_reaches_the_latest_check_and_shows_a_recent_outage(): void
    {
        $this->travelTo('2026-12-15 12:05:00');
        $this->insertChecksEveryMinute(7 * 24 * 60, [1440 => ['status' => 'down', 'response_time_ms' => 100]]);

        $points = $this->chartPoints('7d');

        $this->assertLessThanOrEqual(1009, count($points));
        $this->assertSame('2026-12-15T12:05:00.000000Z', end($points)['checked_at']);
        $this->assertSame(array_column($points, 'checked_at'), collect($points)->pluck('checked_at')->sort()->values()->all());

        $down = array_values(array_filter($points, fn (array $point) => $point['status'] === 'down'));
        $this->assertCount(1, $down);
        $this->assertStringStartsWith('2026-12-14T12:0', $down[0]['checked_at']);
    }

    public function test_seven_day_chart_keeps_the_peak_of_each_slot(): void
    {
        $this->travelTo('2026-12-15 12:09:00');
        $this->insertChecksEveryMinute(10, [4 => ['response_time_ms' => 2100], 6 => ['response_time_ms' => 50]]);

        $points = $this->chartPoints('7d');

        $this->assertSame([[
            'checked_at' => '2026-12-15T12:09:00.000000Z',
            'response_time_ms' => 295,
            'min_ms' => 50,
            'max_ms' => 2100,
            'status' => 'up',
        ]], $points);
    }

    public function test_seven_day_chart_of_a_five_minute_monitor_averages_two_checks_per_slot(): void
    {
        $this->travelTo('2026-12-15 12:05:00');
        foreach ([[0, 200], [5, 100], [10, 400], [15, 300]] as [$minutesAgo, $ms]) {
            MonitorCheck::factory()->create([
                'monitor_id' => $this->monitor->id,
                'status' => 'up',
                'response_time_ms' => $ms,
                'checked_at' => now()->subMinutes($minutesAgo),
            ]);
        }

        $points = $this->chartPoints('7d');

        $this->assertSame([350, 150], array_column($points, 'response_time_ms'));
        $this->assertSame(
            ['2026-12-15T11:55:00.000000Z', '2026-12-15T12:05:00.000000Z'],
            array_column($points, 'checked_at'),
        );
    }

    public function test_raw_chart_keeps_the_latest_checks_when_the_limit_is_reached(): void
    {
        $this->travelTo('2026-12-15 12:05:00');
        // One scheduled and one manual check per minute: 2 880 checks for a limit of 1 500.
        $this->insertChecksEveryMinute(1440);
        $this->insertChecksEveryMinute(1440);

        $chart = $this->chartPoints('24h');

        $this->assertCount(1500, $chart['ms']);
        $this->assertSame(now()->getTimestamp(), $chart['start'] + array_sum($chart['gaps']));
        $this->assertSame(Carbon::parse('2026-12-14 23:36:00')->getTimestamp(), $chart['start']);
    }

    public function test_the_24_hour_chart_sends_each_check_oldest_first_as_columns(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        $this->insertChecksEveryMinute(3, [1 => ['status' => 'down', 'response_time_ms' => 250]]);

        $this->assertSame([
            'start' => now()->subMinutes(2)->getTimestamp(),
            'gaps' => [0, 60, 60],
            'ms' => [100, 250, 100],
            'down' => [1],
        ], $this->chartPoints('24h'));
    }

    /** @param  array<int, array<string, mixed>>  $overrides  Keyed by minutes ago. */
    private function insertChecksEveryMinute(int $count, array $overrides = []): void
    {
        collect(range(0, $count - 1))
            ->map(fn (int $minutesAgo) => array_merge([
                'monitor_id' => $this->monitor->id,
                'status' => 'up',
                'response_time_ms' => 100,
                'status_code' => 200,
                'checked_at' => now()->subMinutes($minutesAgo)->toDateTimeString(),
            ], $overrides[$minutesAgo] ?? []))
            ->chunk(2000)
            ->each(fn ($rows) => MonitorCheck::insert($rows->values()->all()));
    }

    /** @return array<int|string, mixed> */
    private function chartPoints(string $period): array
    {
        return $this->actingAs($this->user)
            ->get(route('monitors.show', ['monitor' => $this->monitor, 'period' => $period]))
            ->assertOk()
            ->viewData('page')['props']['chartData'];
    }
}
