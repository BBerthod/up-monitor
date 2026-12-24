<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use App\Services\NightViewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class NightViewControllerTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
    }

    private function monitor(string $name, CheckStatus $status = CheckStatus::UP, array $attributes = []): Monitor
    {
        $monitor = Monitor::factory()->create([
            'team_id' => $this->team->id, 'name' => $name, 'last_checked_at' => now(), ...$attributes,
        ]);
        MonitorCheck::factory()->create(['monitor_id' => $monitor->id, 'status' => $status, 'checked_at' => now()]);

        return $monitor;
    }

    private function outage(string $name, int $minutes, IncidentSeverity $severity = IncidentSeverity::CRITICAL, array $attributes = []): Monitor
    {
        $monitor = $this->monitor($name, CheckStatus::DOWN, $attributes);
        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id, 'severity' => $severity, 'started_at' => now()->subMinutes($minutes),
        ]);

        return $monitor;
    }

    private function alert(?Monitor $monitor, array $attributes = []): Insight
    {
        return Insight::factory()->create([
            'team_id' => $this->team->id,
            'monitor_id' => $monitor?->id,
            'type' => InsightType::UPTIME_INCIDENT,
            'severity' => InsightSeverity::CRITICAL,
            'acknowledged_at' => null,
            'snoozed_until' => null,
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    private function board(): array
    {
        return app(NightViewService::class)->board($this->team);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/night')->assertRedirect('/login');
    }

    public function test_the_page_has_a_stable_address_and_is_dark_from_the_first_paint(): void
    {
        $this->monitor('example');

        $this->actingAs($this->user)->get('/night')
            ->assertOk()
            ->assertSee('var pageTheme = "dark"', false)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Night')
                ->where('board.monitors', ['total' => 1, 'up' => 1, 'down' => 0, 'pending' => 0])
                ->where('board.outages', [])
                ->where('board.alerts.critical', 0)
                ->where('board.checks.stalled', false));
    }

    public function test_an_open_page_gets_the_board_alone_and_a_signed_out_one_is_told_so(): void
    {
        $this->getJson('/night')->assertUnauthorized();

        $this->outage('example', 5);

        $this->actingAs($this->user)->getJson('/night')
            ->assertOk()
            ->assertJsonPath('monitors.down', 1)
            ->assertJsonPath('outages.0.name', 'example');
    }

    public function test_a_user_without_a_team_gets_an_empty_board(): void
    {
        $this->actingAs(User::factory()->create(['team_id' => null]))->get('/night')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('board.monitors.total', 0));
    }

    public function test_another_team_never_shows(): void
    {
        $other = Team::factory()->create();
        $foreign = $this->outage('foreign', 5);
        $foreign->forceFill(['team_id' => $other->id])->saveQuietly();
        $this->alert($foreign, ['team_id' => $other->id]);

        $board = $this->board();

        $this->assertSame(0, $board['monitors']['total']);
        $this->assertSame([], $board['outages']);
        $this->assertSame(0, $board['alerts']['critical']);
    }

    public function test_the_first_outage_is_the_most_severe_then_priority_then_most_recent(): void
    {
        $this->outage('major, just now', 1, IncidentSeverity::MAJOR);
        $this->outage('critical, old', 300);
        $this->outage('critical, recent', 10);
        $this->outage('critical, priority', 90, attributes: ['is_priority' => true]);

        $this->assertSame(
            ['critical, priority', 'critical, recent', 'critical, old', 'major, just now'],
            array_column($this->board()['outages'], 'name'),
        );
    }

    public function test_an_outage_is_dated_by_its_availability_incident_not_by_an_older_functional_one(): void
    {
        $monitor = $this->outage('example', 12);
        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id, 'cause' => IncidentCause::FUNCTIONAL, 'started_at' => now()->subDay(),
        ]);

        $this->assertSame(now()->subMinutes(12)->toIso8601String(), $this->board()['outages'][0]['since']);
    }

    public function test_a_monitor_down_without_an_incident_yet_has_no_duration_and_no_alert(): void
    {
        $this->monitor('example', CheckStatus::DOWN);

        $outage = $this->board()['outages'][0];

        $this->assertNull($outage['incident_id']);
        $this->assertNull($outage['since']);
        $this->assertNull($outage['alert']);
    }

    public function test_the_alert_of_an_outage_is_the_open_one(): void
    {
        $monitor = $this->outage('example', 12);
        $this->alert($monitor, ['acknowledged_at' => now()->subMinutes(5)]);
        $open = $this->alert($monitor);

        $this->assertSame($open->id, $this->board()['outages'][0]['alert']['id']);
        $this->assertNull($this->board()['outages'][0]['alert']['acknowledged_at']);
    }

    public function test_acknowledging_keeps_the_outage_on_the_page_and_in_its_place(): void
    {
        $first = $this->outage('first', 5);
        $this->outage('second', 60);
        $alert = $this->alert($first);

        // The page reads the board from where this redirect leads.
        $this->actingAs($this->user)->from('/night')
            ->postJson("/insights/{$alert->id}/acknowledge")
            ->assertRedirect('/night');

        $board = $this->board();

        $this->assertSame(2, $board['monitors']['down']);
        $this->assertSame('first', $board['outages'][0]['name']);
        $this->assertSame(now()->toIso8601String(), $board['outages'][0]['alert']['acknowledged_at']);
        $this->assertNull($first->incidents()->first()->resolved_at);
    }

    public function test_an_alert_acknowledged_before_the_outage_is_not_its_alert(): void
    {
        $monitor = $this->outage('example', 12);
        $this->alert($monitor, ['acknowledged_at' => now()->subHours(3)]);

        $this->assertNull($this->board()['outages'][0]['alert']);
    }

    public function test_the_alerts_of_the_listed_outages_are_not_counted_as_something_else(): void
    {
        $this->alert($this->outage('example', 12));
        $this->alert(null, ['type' => InsightType::SERVER_HEALTH, 'severity' => InsightSeverity::WARNING]);

        $this->assertSame(0, $this->board()['alerts']['critical']);
        $this->assertSame(1, $this->board()['alerts']['warnings']);
    }

    public function test_every_other_open_critical_alert_is_counted_and_the_first_ones_are_named(): void
    {
        $down = $this->outage('example', 12);
        // Same monitor, another problem: it does not hide behind the outage.
        $this->alert($down, ['type' => InsightType::SSL_EXPIRY, 'title' => 'Certificate expired']);
        Insight::factory()->count(4)->create([
            'team_id' => $this->team->id, 'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL, 'acknowledged_at' => null, 'snoozed_until' => null,
        ]);
        $this->alert(null, ['type' => InsightType::SERVER_HEALTH, 'acknowledged_at' => now()]);

        $alerts = $this->board()['alerts'];

        $this->assertSame(5, $alerts['critical']);
        $this->assertCount(NightViewService::MAX_ALERTS, $alerts['items']);
    }

    public function test_checks_that_stopped_running_are_reported(): void
    {
        $monitor = $this->monitor('example', attributes: ['interval' => 5]);
        $this->assertFalse($this->board()['checks']['stalled']);

        $monitor->forceFill(['last_checked_at' => now()->subMinutes(11)])->saveQuietly();

        $this->assertTrue($this->board()['checks']['stalled']);
        $this->assertSame(now()->subMinutes(11)->toIso8601String(), $this->board()['checks']['last_at']);
    }

    public function test_the_query_count_does_not_grow_with_the_outages_and_the_list_is_capped(): void
    {
        $this->alert($this->outage('first', 5));
        $few = $this->countQueries();

        foreach (range(1, 14) as $i) {
            $this->alert($this->outage("monitor {$i}", $i));
        }

        $this->assertSame($few, $this->countQueries());
        $this->assertSame(15, $this->board()['monitors']['down']);
        $this->assertCount(NightViewService::MAX_OUTAGES, $this->board()['outages']);
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->board();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
