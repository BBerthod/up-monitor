<?php

namespace Tests\Feature\Console;

use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Events\IncidentConfirmed;
use App\Events\IncidentResolved;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Production 14/12: the reverse proxy in front of Up broke. Besides the 40 sites, Up
 * reported its 2 servers and a cron as silent, because their pings could not get in.
 * Those alerts wait while a shared outage is open and every server is silent.
 */
class InboundReceptionOutageTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    /** @var list<MonitorIncident> */
    private array $incidents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->team = Team::factory()->create();
    }

    public function test_the_14_december_outage_raises_no_silence_alert(): void
    {
        $this->server(1);
        $this->server(2);
        $heartbeat = $this->heartbeatDueIn(10);
        $this->openSharedOutage();

        // 08:39 to 09:20, one sweep every 5 minutes.
        for ($minute = 5; $minute <= 40; $minute += 5) {
            $this->travel(5)->minutes();
            $this->sweep();
        }

        $this->assertSame([0, 0], $this->alerts());
        $this->assertNull($heartbeat->fresh()->alerted_at);
    }

    public function test_one_silent_server_alerts_while_another_still_reports(): void
    {
        $this->server(1);
        $reporting = $this->server(2);
        $this->heartbeatDueIn(10);
        $this->openSharedOutage();

        $this->travel(20)->minutes();
        $this->reports($reporting);
        $this->sweep();

        $this->assertSame([1, 1], $this->alerts());
    }

    public function test_a_single_server_team_alerts_as_before(): void
    {
        $this->server(1);
        $this->openSharedOutage();

        $this->travel(20)->minutes();
        $this->sweep();

        $this->assertSame([1, 0], $this->alerts());
    }

    public function test_a_server_dead_long_before_the_outage_is_not_a_witness(): void
    {
        $this->server(60 * 24 * 20);
        $this->server(1);
        $this->openSharedOutage();

        $this->travel(20)->minutes();
        $this->sweep();

        $this->assertSame([2, 0], $this->alerts());
    }

    public function test_an_outage_of_too_few_monitors_defers_nothing(): void
    {
        $this->server(1);
        $this->server(2);
        $this->openSharedOutage(2);

        $this->travel(20)->minutes();
        $this->sweep();

        $this->assertSame([2, 0], $this->alerts());
    }

    public function test_what_is_still_silent_after_the_outage_alerts(): void
    {
        $this->server(1);
        $back = $this->server(2);
        $this->heartbeatDueIn(10);
        $this->openSharedOutage();
        $this->travel(30)->minutes();
        $this->sweep();
        $this->assertSame([0, 0], $this->alerts());

        foreach ($this->incidents as $incident) {
            $incident->resolve();
            event(new IncidentResolved($incident));
        }
        $this->reports($back);
        $this->sweep();

        $this->assertSame([1, 1], $this->alerts());
    }

    public function test_an_alert_is_deferred_for_an_hour_at_most(): void
    {
        $this->server(0);
        $this->server(0);
        $this->heartbeatDueIn(15);
        $this->openSharedOutage();

        // Everything is due at minute 15.
        $this->travel(74)->minutes();
        $this->sweep();
        $this->assertSame([0, 0], $this->alerts());

        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame([2, 1], $this->alerts());
    }

    private function openSharedOutage(int $monitors = 3): void
    {
        for ($i = 0; $i < $monitors; $i++) {
            $this->incidents[] = $incident = MonitorIncident::factory()->create([
                'monitor_id' => Monitor::factory()->create(['team_id' => $this->team->id])->id,
                'started_at' => now(),
                'cause' => IncidentCause::STATUS_CODE,
            ]);
            event(new IncidentConfirmed($incident));
        }
    }

    private function server(int $lastSeenMinutesAgo): Server
    {
        $server = Server::factory()->for($this->team)->create();
        $this->reports($server, $lastSeenMinutesAgo);

        return $server;
    }

    private function reports(Server $server, int $minutesAgo = 0): void
    {
        ServerMetric::factory()->for($server)->create(['captured_at' => now()->subMinutes($minutesAgo)]);
    }

    private function heartbeatDueIn(int $minutes): Heartbeat
    {
        // 60-minute period + 10 grace (factory defaults).
        return Heartbeat::factory()->for($this->team)->create(['last_ping_at' => now()->subMinutes(70 - $minutes)]);
    }

    private function sweep(): void
    {
        $this->artisan('servers:heartbeat-check', ['--stale-minutes' => 15])->assertExitCode(0);
        $this->artisan('heartbeats:check')->assertExitCode(0);
    }

    /** @return array{int, int} server_health and heartbeat_missed insights. */
    private function alerts(): array
    {
        $count = fn (InsightType $type): int => Insight::withoutGlobalScopes()->where('type', $type->value)->count();

        return [$count(InsightType::SERVER_HEALTH), $count(InsightType::HEARTBEAT_MISSED)];
    }
}
