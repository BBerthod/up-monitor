<?php

namespace Tests\Feature\Services;

use App\DTOs\CheckResult;
use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Events\IncidentConfirmed;
use App\Events\IncidentCreated;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Team;
use App\Services\CheckService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * From check to inbox, with the real listeners (QUEUE_CONNECTION=sync): an outage gets
 * an UPTIME_INCIDENT insight when it is confirmed, i.e. after `alert_after_failures`
 * consecutive failures, and outages of the same cause share one.
 *
 * Measured over 30 days of production: 120 critical insights, about 50 of them for a
 * single failed check and 40 for one reverse proxy outage (14/12).
 */
class CheckServiceIncidentConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
    }

    public function test_a_single_failed_check_never_reaches_the_inbox(): void
    {
        $monitor = $this->monitor();

        $this->down($monitor);
        $this->up($monitor);

        $this->assertDatabaseCount('monitor_incidents', 1);
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_the_insight_appears_at_the_alert_threshold(): void
    {
        $monitor = $this->monitor();

        $this->down($monitor, 2);
        $this->assertDatabaseCount('insights', 0);

        $this->down($monitor);
        $this->assertSame('Monitor DOWN: site.example.com (status_code)', $this->openInsights()->sole()->title);

        $this->down($monitor, 3);
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_a_monitor_alerting_on_the_first_failure_is_mirrored_at_once(): void
    {
        $this->down($this->monitor(['alert_after_failures' => 1]));

        $this->assertCount(1, $this->openInsights());
    }

    public function test_a_confirmed_outage_is_mirrored_even_in_a_deploy_window(): void
    {
        $monitor = $this->monitor(['deploying_until' => now()->addHour()]);

        $this->down($monitor, 3);

        $this->assertNull($monitor->incidents()->sole()->down_notified_at, 'The direct alert is held back.');
        $this->assertCount(1, $this->openInsights());
    }

    public function test_a_lost_threshold_check_does_not_lose_the_insight(): void
    {
        $monitor = $this->monitor();
        $this->down($monitor, 2);

        // The check was stored but its incident logic never ran (lock not acquired).
        MonitorCheck::factory()->for($monitor)->down()->create(['checked_at' => now()]);
        $this->travel(1)->minutes();

        $this->down($monitor);

        $this->assertCount(1, $this->openInsights());
    }

    public function test_an_insight_acknowledged_by_hand_does_not_come_back_while_the_outage_lasts(): void
    {
        $monitor = $this->monitor();
        $this->down($monitor, 3);
        $this->openInsights()->sole()->acknowledge();

        $this->down($monitor, 3);

        $this->assertCount(0, $this->openInsights());
    }

    public function test_a_slow_response_incident_is_confirmed_when_it_opens(): void
    {
        Event::fake([IncidentConfirmed::class]);
        $monitor = $this->monitor(['critical_threshold_ms' => 500]);

        for ($i = 0; $i < 3; $i++) {
            Event::assertNotDispatched(IncidentConfirmed::class);
            $this->record($monitor, new CheckResult(CheckStatus::UP, 900, 200));
        }

        Event::assertDispatchedTimes(IncidentConfirmed::class, 1);
    }

    public function test_the_14_december_outage_is_one_insight_naming_every_site(): void
    {
        $team = Team::factory()->create();

        // Minute of the first failure => number of monitors: gaps of 0, 1, 15, 1, 14, 8, 3 min.
        $batches = [0 => 22, 1 => 5, 16 => 3, 17 => 4, 31 => 3, 39 => 2, 42 => 1];
        $startMinutes = [];
        foreach ($batches as $minute => $count) {
            array_push($startMinutes, ...array_fill(0, $count, $minute));
        }
        $monitors = array_map(
            fn (int $i): Monitor => $this->monitor(['team_id' => $team->id, 'url' => "https://site{$i}.example.com"]),
            array_keys($startMinutes),
        );
        $this->assertCount(40, $monitors);

        $start = now()->copy();
        for ($minute = 0; $minute <= 44; $minute++) {
            foreach ($monitors as $i => $monitor) {
                $failures = $minute - $startMinutes[$i];
                if ($failures >= 0 && $failures < 3) {
                    $this->travelTo($start->copy()->addMinutes($minute));
                    app(CheckService::class)->record($monitor, $this->failure());
                }
            }
        }

        $insight = Insight::withoutGlobalScopes()->where('type', InsightType::UPTIME_INCIDENT->value)->sole();
        $this->assertSame(
            '40 monitors DOWN: site0.example.com, site1.example.com, site2.example.com +37 (status_code)',
            $insight->title,
        );
        $this->assertEqualsCanonicalizing(
            array_map(fn (int $i): string => "site{$i}.example.com", range(0, 39)),
            array_column($insight->payload['incidents'], 'hostname'),
        );

        // Everything recovers: the insight closes with the last monitor only.
        foreach ($monitors as $monitor) {
            $this->assertNull($insight->refresh()->acknowledged_at);
            $this->up($monitor);
        }
        $this->assertNotNull($insight->refresh()->acknowledged_at);
        $this->assertDatabaseCount('insights', 1);
    }

    /** @param  array<string, mixed>  $attributes */
    private function monitor(array $attributes = []): Monitor
    {
        return Monitor::factory()->create($attributes + [
            'url' => 'https://site.example.com',
            'alert_after_failures' => 3,
        ]);
    }

    private function failure(): CheckResult
    {
        return new CheckResult(CheckStatus::DOWN, 50, 404, cause: IncidentCause::STATUS_CODE);
    }

    private function down(Monitor $monitor, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->record($monitor, $this->failure());
        }
    }

    private function up(Monitor $monitor): void
    {
        $this->record($monitor, new CheckResult(CheckStatus::UP, 50, 200));
    }

    private function record(Monitor $monitor, CheckResult $result): void
    {
        app(CheckService::class)->record($monitor, $result);
        $this->travel(1)->minutes();
    }

    /** @return Collection<int, Insight> */
    private function openInsights(): Collection
    {
        return Insight::withoutGlobalScopes()
            ->where('type', InsightType::UPTIME_INCIDENT->value)
            ->whereNull('acknowledged_at')
            ->get();
    }

    // ── Shared outage ────────────────────────────────────────────────────

    public function test_a_short_outage_of_several_sites_is_one_insight_before_any_threshold(): void
    {
        // 01/12: every site was back before its third failure, and nothing was said.
        $sites = $this->sites(4);

        $this->down($sites[0]);
        $this->down($sites[1]);
        $this->assertDatabaseCount('insights', 0);

        $this->down($sites[2]);
        $this->down($sites[3]);

        $this->assertStringStartsWith('4 monitors DOWN', $this->openInsights()->sole()->title);

        array_map($this->up(...), $sites);
        $this->assertCount(0, $this->openInsights());
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_sites_that_fell_in_the_same_second_are_named_in_the_order_they_fell(): void
    {
        $sites = $this->sites(3);

        // started_at is stored to the second, so the three incidents tie. PostgreSQL then
        // returns them in storage order, which follows updates and autovacuum: rewriting
        // the first two sites' rows puts them after the third one.
        Event::listen(function (IncidentCreated $event) use ($sites): void {
            if ($event->incident->monitor_id === $sites[2]->id) {
                $first = [$sites[0]->id, $sites[1]->id];
                DB::table('monitors')->whereIn('id', $first)->update(['last_checked_at' => now()->subSecond()]);
                DB::table('monitor_incidents')->whereIn('monitor_id', $first)->update(['notes' => 'rewritten']);
            }
        });

        foreach ($sites as $site) {
            app(CheckService::class)->record($site, $this->failure());
        }

        $this->assertSame(
            '3 monitors DOWN: site1.example.com, site2.example.com, site3.example.com (status_code)',
            $this->openInsights()->sole()->title,
        );
    }

    public function test_failures_that_are_not_the_same_outage_stay_blips(): void
    {
        // Three monitors of one host.
        foreach (['a', 'b', 'c'] as $path) {
            app(CheckService::class)->record($this->monitor(['team_id' => ($team ??= Team::factory()->create())->id, 'url' => "https://one.example.com/{$path}"]), $this->failure());
        }

        // Two causes.
        [$first, $second, $third] = $this->sites(3);
        app(CheckService::class)->record($first, $this->failure());
        app(CheckService::class)->record($second, $this->failure());
        app(CheckService::class)->record($third, new CheckResult(CheckStatus::DOWN, 0, null, cause: IncidentCause::TIMEOUT));

        // One site being deployed.
        $sites = $this->sites(3);
        $sites[2]->update(['deploying_until' => now()->addMinutes(10)]);
        array_map(fn (Monitor $m) => app(CheckService::class)->record($m, $this->failure()), $sites);

        // Three teams.
        foreach (range(1, 3) as $i) {
            app(CheckService::class)->record($this->monitor(['url' => "https://team{$i}.example.com"]), $this->failure());
        }

        // One after the other, each one back up first.
        foreach ($this->sites(3) as $site) {
            $this->down($site);
            $this->up($site);
        }

        $this->assertDatabaseCount('insights', 0);
    }

    /** @return list<Monitor> Monitors of one team, on as many hosts. */
    private function sites(int $count): array
    {
        $team = Team::factory()->create();

        return array_map(
            fn (int $i): Monitor => $this->monitor(['team_id' => $team->id, 'url' => "https://site{$i}.example.com"]),
            range(1, $count),
        );
    }
}
