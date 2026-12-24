<?php

namespace Tests\Feature\Listeners;

use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Enums\InsightType;
use App\Enums\SiteTrackingStatus;
use App\Events\IncidentConfirmed;
use App\Events\IncidentResolved;
use App\Listeners\CreateUptimeInsight;
use App\Listeners\ResolveUptimeInsight;
use App\Models\FunctionalCheck;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\SiteTrackingService;
use App\Services\TriageService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Monitors that go down together for the same cause share one UPTIME_INCIDENT insight,
 * which closes with the last of them.
 */
class UptimeInsightGroupingTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->travelTo(now()->startOfSecond());
        $this->team = Team::factory()->create();
    }

    // ── Joining ──────────────────────────────────────────────────────────

    public function test_a_monitor_joins_the_open_insight_of_the_same_cause(): void
    {
        $first = $this->incident('a.example.com');
        $this->confirm($first);
        $insight = $this->openInsights()->sole();
        $insight->update(['notified_at' => now()]);
        $second = $this->incident('b.example.com', 5);
        $this->confirm($second);

        $group = $this->openInsights()->sole();
        $this->assertSame($insight->id, $group->id);
        $this->assertSame('2 monitors DOWN: a.example.com, b.example.com (status_code)', $group->title);
        $this->assertNotNull($group->notified_at, 'Joining must not trigger the alert again.');

        // The flat keys and the row still describe the first incident.
        $this->assertSame($first->monitor_id, $group->monitor_id);
        $this->assertSame('a.example.com', $group->site);
        $this->assertSame($first->id, $group->payload['incident_id']);
        $this->assertSame('status_code', $group->payload['cause']);
        $this->assertSame([
            ['monitor_id' => $first->monitor_id, 'incident_id' => $first->id, 'hostname' => 'a.example.com', 'started_at' => $first->started_at->toIso8601String()],
            ['monitor_id' => $second->monitor_id, 'incident_id' => $second->id, 'hostname' => 'b.example.com', 'started_at' => $second->started_at->toIso8601String()],
        ], $group->payload['incidents']);
    }

    public function test_another_cause_gets_its_own_insight(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $this->confirm($this->incident('b.example.com', 0, ['cause' => IncidentCause::SSL]));

        $this->assertCount(2, $this->openInsights());
    }

    public function test_an_outage_starting_outside_the_window_gets_its_own_insight(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $this->confirm($this->incident('b.example.com', 19));
        $this->assertCount(1, $this->openInsights());

        // 20 min after b, the latest of the group.
        $this->confirm($this->incident('c.example.com', 39));

        $this->assertCount(2, $this->openInsights());
    }

    public function test_a_slow_monitor_confirmed_late_joins_the_group_it_started_with(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $this->confirm($this->incident('b.example.com', 15));
        $this->confirm($this->incident('c.example.com', 30));

        // Failed with a, but its 5-minute interval confirms it after c.
        $this->confirm($this->incident('d.example.com', 1));

        $this->assertStringStartsWith('4 monitors DOWN', $this->openInsights()->sole()->title);
    }

    public function test_another_team_gets_its_own_insight(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $this->team = Team::factory()->create();
        $this->confirm($this->incident('b.example.com'));

        $this->assertCount(2, $this->openInsights());
    }

    public function test_a_snoozed_insight_does_not_swallow_a_new_site(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $this->openInsights()->sole()->snooze(now()->addDay());

        $this->confirm($this->incident('b.example.com', 1));

        $this->assertCount(2, $this->openInsights());
    }

    public function test_a_monitor_falling_again_is_listed_once(): void
    {
        $this->confirm($this->incident('a.example.com'));
        $flapping = $this->incident('b.example.com', 1);
        $this->confirm($flapping);
        $this->resolve($flapping);

        $again = MonitorIncident::factory()->create([
            'monitor_id' => $flapping->monitor_id,
            'started_at' => now()->addMinutes(12),
            'severity' => IncidentSeverity::MAJOR,
        ]);
        $this->confirm($again);
        $this->confirm($again);

        $insight = $this->openInsights()->sole();
        $this->assertStringStartsWith('2 monitors DOWN', $insight->title);
        $this->assertSame([$again->id], collect($insight->payload['incidents'])->where('monitor_id', $flapping->monitor_id)->pluck('incident_id')->all());
    }

    public function test_a_new_outage_is_not_swallowed_by_an_old_group_one_monitor_keeps_open(): void
    {
        $recovered = $this->incident('a.example.com');
        $this->confirm($recovered);
        $this->confirm($this->incident('dead.example.com'));
        $this->resolve($recovered);

        $this->travel(1)->days();
        $this->confirm(MonitorIncident::factory()->create(['monitor_id' => $recovered->monitor_id, 'started_at' => now()]));

        $this->assertCount(2, $this->openInsights());
    }

    public function test_a_resolved_incident_is_not_mirrored_by_a_late_job(): void
    {
        $incident = $this->incident('a.example.com');
        $incident->resolve();

        $this->confirm($incident);

        $this->assertDatabaseCount('insights', 0);
    }

    public function test_a_lock_timeout_fails_the_job_so_the_queue_retries_it(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $incident = $this->incident('a.example.com');
        $lock = Cache::lock("uptime-insight:team:{$this->team->id}", 3600);
        $lock->get();

        try {
            $this->confirm($incident);
            $this->fail('A lock that cannot be taken must not be swallowed.');
        } catch (LockTimeoutException) {
            $this->assertDatabaseCount('insights', 0);
        }

        $lock->release();
        $this->confirm($incident);
        $this->assertCount(1, $this->openInsights());
    }

    // ── Functional incidents ─────────────────────────────────────────────

    public function test_functional_incidents_are_never_grouped(): void
    {
        $this->confirm($this->functionalIncident('a.example.com'));
        $this->confirm($this->functionalIncident('b.example.com'));
        $this->confirm($this->incident('c.example.com'));

        $insights = $this->openInsights();
        $this->assertCount(3, $insights);
        $this->assertCount(2, $insights->filter(fn (Insight $i): bool => str_starts_with($i->title, 'Functional check failed')));
    }

    public function test_an_older_functional_incident_neither_hides_a_monitor_nor_holds_the_group_open(): void
    {
        $functional = $this->functionalIncident('a.example.com');
        $this->confirm($functional);

        $down = $this->incident('a.example.com', 0, ['monitor_id' => $functional->monitor_id]);
        $other = $this->incident('b.example.com');
        $this->confirm($down);
        $this->confirm($other);
        $this->assertCount(2, $this->openInsights());

        $this->resolve($down);
        $this->resolve($other);

        $this->assertStringStartsWith('Functional check failed', $this->openInsights()->sole()->title);
    }

    // ── Closing ──────────────────────────────────────────────────────────

    public function test_the_group_closes_with_its_last_monitor_whichever_it_is(): void
    {
        $first = $this->incident('a.example.com');
        $second = $this->incident('b.example.com');
        $this->confirm($first);
        $this->confirm($second);
        $insight = $this->openInsights()->sole();

        $this->resolve($first);
        $this->assertNull($insight->refresh()->acknowledged_at);

        $this->resolve($second);
        $this->assertNotNull($insight->refresh()->acknowledged_at);
    }

    public function test_deleting_a_monitor_neither_closes_the_group_early_nor_holds_it(): void
    {
        $first = $this->incident('a.example.com');
        $second = $this->incident('b.example.com');
        $this->confirm($first);
        $this->confirm($second);
        $insight = $this->openInsights()->sole();

        $this->actingAs(User::factory()->create(['team_id' => $this->team->id]))
            ->delete(route('monitors.destroy', $first->monitor))
            ->assertRedirect();
        $this->assertNull($insight->refresh()->monitor_id);
        $this->assertNull($insight->acknowledged_at);

        $this->resolve($second);
        $this->assertNotNull($insight->refresh()->acknowledged_at);
    }

    public function test_the_stale_command_closes_only_groups_without_any_down_monitor(): void
    {
        $over = [$this->incident('a.example.com'), $this->incident('b.example.com')];
        array_map($this->confirm(...), $over);
        $overInsight = $this->openInsights()->sole();
        // Closed without their events: one resolved, one gone with its monitor (API deletion).
        $over[0]->resolve();
        $over[1]->monitor->delete();

        $live = [
            $this->incident('c.example.com', 0, ['cause' => IncidentCause::ERROR]),
            $this->incident('d.example.com', 0, ['cause' => IncidentCause::ERROR]),
        ];
        array_map($this->confirm(...), $live);
        $live[0]->resolve();

        $this->artisan('incidents:resolve-stale')->assertExitCode(0);
        $this->assertNull($overInsight->refresh()->acknowledged_at, 'Dry-run.');

        $this->artisan('incidents:resolve-stale', ['--force' => true])->assertExitCode(0);

        $this->assertNotNull($overInsight->refresh()->acknowledged_at);
        $this->assertSame($live[0]->id, $this->openInsights()->sole()->payload['incident_id']);
    }

    // ── Other readers ────────────────────────────────────────────────────

    public function test_a_grouped_site_still_shows_the_outage_until_it_recovers(): void
    {
        $sites = Site::factory()->count(2)->create(['team_id' => $this->team->id]);
        $this->confirm($this->incident('a.example.com', 0, [], $sites[0]));
        $second = $this->incident('b.example.com', 0, [], $sites[1]);
        $this->confirm($second);

        $triage = app(TriageService::class);
        $ofSite = fn (): int => $triage->forSite($triage->open($this->team), $sites[1])->count();
        $ofMonitor = fn (): int => $triage->forMonitor($triage->open($this->team), $second->monitor_id)->count();

        $this->assertSame([1, 1], [$ofSite(), $ofMonitor()]);

        $this->resolve($second);

        $this->assertSame([0, 0], [$ofSite(), $ofMonitor()]);
    }

    public function test_setting_a_site_aside_keeps_the_outage_open_for_the_others(): void
    {
        $site = Site::factory()->create(['team_id' => $this->team->id]);
        $this->confirm($this->incident('a.example.com', 0, [], $site));
        $other = $this->incident('b.example.com');
        $this->confirm($other);

        app(SiteTrackingService::class)->change($site, SiteTrackingStatus::PAUSED);

        $this->assertCount(1, $this->openInsights());
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $attributes */
    private function incident(string $host, int $minute = 0, array $attributes = [], ?Site $site = null): MonitorIncident
    {
        return MonitorIncident::factory()->create($attributes + [
            'monitor_id' => $attributes['monitor_id'] ?? $this->monitor($host, $site)->id,
            'started_at' => now()->addMinutes($minute),
            'cause' => IncidentCause::STATUS_CODE,
            'severity' => IncidentSeverity::MAJOR,
        ]);
    }

    private function functionalIncident(string $host): MonitorIncident
    {
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor($host)->id]);

        return $this->incident($host, 0, [
            'monitor_id' => $check->monitor_id,
            'functional_check_id' => $check->id,
            'cause' => IncidentCause::FUNCTIONAL,
        ]);
    }

    private function monitor(string $host, ?Site $site = null): Monitor
    {
        return Monitor::factory()->create([
            'team_id' => $this->team->id,
            'site_id' => $site?->id,
            'url' => "https://{$host}",
        ]);
    }

    private function confirm(MonitorIncident $incident): void
    {
        (new CreateUptimeInsight)->handle(new IncidentConfirmed($incident));
    }

    private function resolve(MonitorIncident $incident): void
    {
        $incident->resolve();
        (new ResolveUptimeInsight)->handle(new IncidentResolved($incident));
    }

    /** @return Collection<int, Insight> */
    private function openInsights(): Collection
    {
        return Insight::withoutGlobalScopes()
            ->where('type', InsightType::UPTIME_INCIDENT->value)
            ->whereNull('acknowledged_at')
            ->get();
    }
}
