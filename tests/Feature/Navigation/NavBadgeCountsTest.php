<?php

namespace Tests\Feature\Navigation;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Each navigation badge counts exactly what the page of its entry lists as
 * needing action (shared Inertia prop triage.pages / triage.counts).
 */
class NavBadgeCountsTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
    }

    private function triage(): array
    {
        $response = $this->actingAs($this->user)->get(route('dashboard'));
        $response->assertOk();

        return $response->viewData('page')['props']['triage'];
    }

    public function test_containers_badge_counts_open_container_insights(): void
    {
        $make = fn (array $attrs = []) => Insight::factory()->create($attrs + [
            'team_id' => $this->team->id, 'site' => 'example.com', 'title' => 'Example container alert',
            'type' => InsightType::CONTAINER_HEALTH, 'severity' => InsightSeverity::WARNING,
        ]);
        $make();
        $make(['severity' => InsightSeverity::CRITICAL]);
        $make(['severity' => InsightSeverity::INFO]);
        $make(['acknowledged_at' => now()]);
        $make(['snoozed_until' => now()->addHour()]);
        $make(['team_id' => Team::factory()->create(['name' => 'Other Example'])->id]);
        $make(['type' => InsightType::SERVER_HEALTH]);
        $this->assertSame(['total' => 2, 'critical' => 1], $this->triage()['pages']['containers']);
    }

    public function test_incidents_badge_counts_only_ongoing_incidents_of_the_team(): void
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->team->id]);
        MonitorIncident::factory()->count(2)->create(['monitor_id' => $monitor->id]);
        MonitorIncident::factory()->resolved()->create(['monitor_id' => $monitor->id]);

        $other = Monitor::factory()->create(['team_id' => Team::factory()->create()->id]);
        MonitorIncident::factory()->create(['monitor_id' => $other->id]);

        // An availability-domain insight that is not an incident must not count.
        Insight::factory()->unacknowledged()->create([
            'team_id' => $this->team->id,
            'type' => InsightType::SSL_EXPIRY->value,
            'severity' => InsightSeverity::CRITICAL->value,
        ]);

        $this->assertSame(2, $this->triage()['pages']['incidents']);
    }

    public function test_action_plan_badge_matches_the_plan_total_actionable(): void
    {
        $make = fn (array $attrs) => Insight::factory()->unacknowledged()->create(['team_id' => $this->team->id] + $attrs);

        $make(['type' => InsightType::STRIKING_DISTANCE->value, 'severity' => InsightSeverity::OPPORTUNITY->value]);
        $make(['type' => InsightType::TRAFFIC_CHANGE->value, 'severity' => InsightSeverity::WARNING->value]);
        // Not actionable SEO tasks, or already handled: excluded.
        $make(['type' => InsightType::UPTIME_INCIDENT->value, 'severity' => InsightSeverity::CRITICAL->value]);
        $make(['type' => InsightType::SERVER_HEALTH->value, 'severity' => InsightSeverity::CRITICAL->value]);
        Insight::factory()->acknowledged()->create(['team_id' => $this->team->id, 'type' => InsightType::CTR_CHANGE->value]);
        Insight::factory()->unacknowledged()->create(['team_id' => Team::factory()->create()->id, 'type' => InsightType::CTR_CHANGE->value]);

        $badge = $this->triage()['pages']['action_plan'];

        $this->assertSame(2, $badge);
        $this->actingAs($this->user)->get(route('action-plan.index'))
            ->assertInertia(fn ($page) => $page->where('actions.total_actionable', $badge));
    }

    public function test_inbox_badge_keeps_open_warning_and_critical_insights(): void
    {
        $make = fn (InsightSeverity $s, string $type) => Insight::factory()->unacknowledged()->create([
            'team_id' => $this->team->id, 'severity' => $s->value, 'type' => $type,
        ]);
        $make(InsightSeverity::CRITICAL, InsightType::SERVER_HEALTH->value);
        $make(InsightSeverity::WARNING, InsightType::TRAFFIC_CHANGE->value);
        $make(InsightSeverity::INFO, InsightType::TRAFFIC_CHANGE->value);

        $counts = $this->triage()['counts'];

        $this->assertSame(2, $counts['total']);
        $this->assertSame(1, $counts['critical']);
    }

    public function test_entries_without_a_to_handle_notion_get_no_shared_badge_count(): void
    {
        $pages = $this->triage()['pages'];

        $this->assertEqualsCanonicalizing(['incidents', 'action_plan', 'containers'], array_keys($pages));
    }
}
