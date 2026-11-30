<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitorUptimeInsightCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function userWithMonitor(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        return [$user, $monitor];
    }

    private function openUptimeInsight(Monitor $monitor): Insight
    {
        $incident = MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'resolved_at' => null,
        ]);

        return Insight::factory()->create([
            'team_id' => $monitor->team_id,
            'monitor_id' => $monitor->id,
            'site' => 'example.com',
            'type' => InsightType::UPTIME_INCIDENT->value,
            'acknowledged_at' => null,
            'payload' => ['incident_id' => $incident->id],
        ]);
    }

    public function test_deleting_a_monitor_acknowledges_its_open_uptime_insight(): void
    {
        [$user, $monitor] = $this->userWithMonitor();
        $insight = $this->openUptimeInsight($monitor);

        $this->actingAs($user)
            ->delete(route('monitors.destroy', $monitor))
            ->assertRedirect(route('monitors.index'));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertDatabaseMissing('monitors', ['id' => $monitor->id]);
    }

    public function test_bulk_deleting_a_monitor_acknowledges_its_open_uptime_insight(): void
    {
        [$user, $monitor] = $this->userWithMonitor();
        $insight = $this->openUptimeInsight($monitor);

        $this->actingAs($user)
            ->post(route('monitors.bulk-action'), [
                'action' => 'delete',
                'ids' => [$monitor->id],
            ])
            ->assertRedirect();

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_purging_incidents_acknowledges_the_open_uptime_insight(): void
    {
        [$user, $monitor] = $this->userWithMonitor();
        $insight = $this->openUptimeInsight($monitor);

        $this->actingAs($user)
            ->delete(route('monitors.purge', $monitor), [
                'target' => 'incidents',
                'period' => 'all',
            ])
            ->assertRedirect();

        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertDatabaseMissing('monitor_incidents', ['monitor_id' => $monitor->id]);
    }

    public function test_purging_old_incidents_leaves_the_insight_open_if_a_recent_incident_remains(): void
    {
        [$user, $monitor] = $this->userWithMonitor();

        $old = MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => now()->subDays(40),
            'resolved_at' => null,
        ]);

        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => now()->subDays(2),
            'resolved_at' => null,
        ]);

        $insight = Insight::factory()->create([
            'team_id' => $monitor->team_id,
            'monitor_id' => $monitor->id,
            'site' => 'example.com',
            'type' => InsightType::UPTIME_INCIDENT->value,
            'acknowledged_at' => null,
            'payload' => ['incident_id' => $old->id],
        ]);

        $this->actingAs($user)
            ->delete(route('monitors.purge', $monitor), [
                'target' => 'incidents',
                'period' => '30d',
            ])
            ->assertRedirect();

        $this->assertNull($insight->fresh()->acknowledged_at);
        $this->assertDatabaseMissing('monitor_incidents', ['id' => $old->id]);
    }

    public function test_team_incident_purge_acknowledges_open_uptime_insights(): void
    {
        [$user, $monitor] = $this->userWithMonitor();
        $insight = $this->openUptimeInsight($monitor);

        $this->actingAs($user)
            ->delete(route('settings.purge'), [
                'target' => 'incidents',
                'period' => 'all',
            ])
            ->assertRedirect();

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }
}
