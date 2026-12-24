<?php

namespace Tests\Feature\Services;

use App\Enums\ChannelType;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Services\OverviewSeriesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OverviewSeriesServiceTest extends TestCase
{
    use RefreshDatabase;

    private OverviewSeriesService $service;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(OverviewSeriesService::class);
        $this->now = Carbon::parse('2026-12-10 14:35:00');
    }

    private function monitor(Team $team, array $attributes = []): Monitor
    {
        return Monitor::factory()->create(array_merge(['team_id' => $team->id, 'is_active' => true], $attributes));
    }

    private function check(Monitor $monitor, string $at, int $ms, string $status = 'up'): void
    {
        MonitorCheck::factory()->create([
            'monitor_id' => $monitor->id,
            'checked_at' => $at,
            'response_time_ms' => $ms,
            'status' => $status,
        ]);
    }

    // ── response time ────────────────────────────────────────────────────────

    public function test_response_time_has_24_chronological_hourly_points_with_empty_hours_null(): void
    {
        $team = Team::factory()->create();
        $monitor = $this->monitor($team);

        $this->check($monitor, '2026-12-10 14:10:00', 100);
        $this->check($monitor, '2026-12-10 14:20:00', 201);
        $this->check($monitor, '2026-12-10 12:00:00', 300);

        $series = $this->service->responseTime24h($team, $this->now);

        $this->assertCount(24, $series);
        $this->assertSame('2026-12-09T15:00:00+00:00', $series[0]['hour']);
        $this->assertSame('2026-12-10T14:00:00+00:00', $series[23]['hour']);
        $this->assertSame(151, $series[23]['avg_ms']);
        $this->assertSame(300, $series[21]['avg_ms']);
        $this->assertNull($series[22]['avg_ms']);
        $this->assertNull($series[0]['avg_ms']);
    }

    public function test_response_time_bounds_exclude_older_checks_and_include_the_first_hour(): void
    {
        $team = Team::factory()->create();
        $monitor = $this->monitor($team);

        $this->check($monitor, '2026-12-09 14:59:59', 999);
        $this->check($monitor, '2026-12-09 15:00:00', 400);

        $series = $this->service->responseTime24h($team, $this->now);

        $this->assertSame(400, $series[0]['avg_ms']);
        $this->assertCount(1, array_filter($series, fn ($p) => $p['avg_ms'] !== null));
    }

    public function test_response_time_ignores_inactive_monitors_and_other_teams(): void
    {
        $team = Team::factory()->create();
        $other = Team::factory()->create();

        $this->check($this->monitor($team, ['is_active' => false]), '2026-12-10 14:10:00', 500);
        $this->check($this->monitor($other), '2026-12-10 14:10:00', 700);
        $this->check($this->monitor($team), '2026-12-10 14:10:00', 100);

        $series = $this->service->responseTime24h($team, $this->now);

        $this->assertSame(100, $series[23]['avg_ms']);
    }

    // ── server CPU ───────────────────────────────────────────────────────────

    public function test_server_cpu_averages_per_hour_and_leaves_empty_hours_null(): void
    {
        $team = Team::factory()->create();
        $server = Server::factory()->create(['team_id' => $team->id, 'is_active' => true]);

        foreach ([['2026-12-10 14:05:00', 10], ['2026-12-10 14:35:00', 21], ['2026-12-10 13:05:00', 40], ['2026-12-09 14:59:00', 99]] as [$at, $cpu]) {
            ServerMetric::factory()->create(['server_id' => $server->id, 'cpu_percent' => $cpu, 'captured_at' => $at]);
        }

        $series = $this->service->serverCpu24h($team, $server->id, $this->now);

        $this->assertCount(24, $series);
        $this->assertSame(15.5, $series[23]['avg']);
        $this->assertSame(40.0, $series[22]['avg']);
        $this->assertNull($series[21]['avg']);
        $this->assertNull($series[0]['avg']);
    }

    public function test_server_cpu_is_empty_for_a_server_of_another_team(): void
    {
        $team = Team::factory()->create();
        $foreign = Server::factory()->create(['team_id' => Team::factory()->create()->id, 'is_active' => true]);
        ServerMetric::factory()->create(['server_id' => $foreign->id, 'cpu_percent' => 50, 'captured_at' => '2026-12-10 14:05:00']);

        $this->assertSame([], $this->service->serverCpu24h($team, $foreign->id, $this->now));
    }

    // ── incidents ────────────────────────────────────────────────────────────

    public function test_incidents_cover_seven_days_up_to_today_with_zeros_filled(): void
    {
        $team = Team::factory()->create();
        $monitor = $this->monitor($team);

        foreach (['2026-12-10 00:00:00', '2026-12-10 23:59:59', '2026-12-07 08:00:00', '2026-12-04 00:00:00', '2026-12-03 23:59:59'] as $at) {
            MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => $at]);
        }
        // Another team's incident never counts.
        MonitorIncident::factory()->create(['monitor_id' => $this->monitor(Team::factory()->create())->id, 'started_at' => '2026-12-10 09:00:00']);

        $series = $this->service->incidents7d($team, $this->now);

        $this->assertSame([
            ['date' => '2026-12-04', 'count' => 1],
            ['date' => '2026-12-05', 'count' => 0],
            ['date' => '2026-12-06', 'count' => 0],
            ['date' => '2026-12-07', 'count' => 1],
            ['date' => '2026-12-08', 'count' => 0],
            ['date' => '2026-12-09', 'count' => 0],
            ['date' => '2026-12-10', 'count' => 2],
        ], $series);
    }

    // ── channels ─────────────────────────────────────────────────────────────

    public function test_channel_types_are_active_sorted_distinct_and_team_scoped(): void
    {
        $team = Team::factory()->create();

        NotificationChannel::factory()->create(['team_id' => $team->id, 'type' => ChannelType::SLACK]);
        NotificationChannel::factory()->create(['team_id' => $team->id, 'type' => ChannelType::EMAIL]);
        NotificationChannel::factory()->create(['team_id' => $team->id, 'type' => ChannelType::EMAIL]);
        NotificationChannel::factory()->create(['team_id' => $team->id, 'type' => ChannelType::NTFY, 'is_active' => false]);
        NotificationChannel::factory()->create(['team_id' => Team::factory()->create()->id, 'type' => ChannelType::PUSH]);

        $this->assertSame(['email', 'slack'], $this->service->channelTypes($team));
    }

    // ── previous SLA ─────────────────────────────────────────────────────────

    public function test_sla_previous_is_null_without_a_check_last_month(): void
    {
        $team = Team::factory()->create();
        $monitor = $this->monitor($team);
        $this->check($monitor, '2026-12-02 10:00:00', 100);
        $this->check($monitor, '2026-10-31 23:59:59', 100, 'down');

        $this->assertNull($this->service->slaPrevious($team, $this->now));
        $this->assertNull($this->service->slaPrevious(Team::factory()->create(), $this->now));
    }

    public function test_sla_previous_is_the_uptime_of_the_previous_calendar_month(): void
    {
        $team = Team::factory()->create();
        $monitor = $this->monitor($team);

        $this->check($monitor, '2026-11-01 00:00:00', 100);
        $this->check($monitor, '2026-11-15 10:00:00', 100);
        $this->check($monitor, '2026-11-20 10:00:00', 100);
        $this->check($monitor, '2026-11-30 23:59:59', 100, 'down');
        // Outside the month: this month and the one before.
        $this->check($monitor, '2026-12-01 00:00:00', 100, 'down');
        $this->check($monitor, '2026-10-31 23:59:59', 100, 'down');
        // Another team.
        $this->check($this->monitor(Team::factory()->create()), '2026-11-10 10:00:00', 100, 'down');

        $this->assertSame(75.0, $this->service->slaPrevious($team, $this->now));
    }
}
