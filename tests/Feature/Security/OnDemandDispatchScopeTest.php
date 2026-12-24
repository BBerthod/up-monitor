<?php

namespace Tests\Feature\Security;

use App\Enums\MonitorType;
use App\Jobs\DetectOrphanMonitors;
use App\Jobs\DetectSslExpiry;
use App\Jobs\DispatchInsights;
use App\Jobs\DispatchKpiCollection;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\Team;
use App\Models\User;
use App\Services\HealthScoreService;
use App\Services\KpiCollector;
use App\Services\KpiRegressionDetector;
use App\Services\OrphanMonitorDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class OnDemandDispatchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function monitorFor(Team $team, string $url): Monitor
    {
        return Monitor::factory()->for($team)->create([
            'type' => MonitorType::HTTP,
            'url' => $url,
            'is_active' => true,
            'site_id' => null,
        ]);
    }

    public function test_member_token_dispatches_kpi_collection_for_its_own_team_only(): void
    {
        Queue::fake();
        $team = Team::factory()->create();
        Sanctum::actingAs(User::factory()->create(['team_id' => $team->id]), ['*']);

        $this->postJson('/api/kpi/collect')->assertStatus(202);

        Queue::assertPushed(DispatchKpiCollection::class, fn ($job) => $job->teamId === $team->id);
    }

    public function test_member_token_dispatches_insights_for_its_own_team_only(): void
    {
        Queue::fake();
        $team = Team::factory()->create();
        Sanctum::actingAs(User::factory()->create(['team_id' => $team->id]), ['*']);

        $this->postJson('/api/insights/dispatch')->assertStatus(202);

        Queue::assertPushed(DispatchInsights::class, fn ($job) => $job->teamId === $team->id);
    }

    public function test_super_admin_token_keeps_the_platform_wide_run(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->superAdmin()->create(['team_id' => Team::factory()->create()->id]), ['*']);

        $this->postJson('/api/kpi/collect')->assertStatus(202);

        Queue::assertPushed(DispatchKpiCollection::class, fn ($job) => $job->teamId === null);
    }

    public function test_on_demand_endpoints_are_throttled(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create(['team_id' => Team::factory()->create()->id]), ['*']);

        $this->postJson('/api/kpi/collect')->assertStatus(202);
        $this->postJson('/api/kpi/collect')->assertStatus(202);
        $this->postJson('/api/kpi/collect')->assertStatus(429);
    }

    public function test_insight_run_restricted_to_a_team_ignores_other_teams(): void
    {
        Bus::fake();
        $a = Team::factory()->create();
        $b = Team::factory()->create();
        $this->monitorFor($a, 'https://a.example');
        $this->monitorFor($b, 'https://b.example');

        (new DispatchInsights($a->id))->handle();

        Bus::assertDispatchedTimes(DetectSslExpiry::class, 1);
    }

    public function test_insight_run_restricted_to_a_team_scans_orphan_monitors_of_that_team_only(): void
    {
        Bus::fake();
        $a = Team::factory()->create();
        $b = Team::factory()->create();
        $this->monitorFor($a, 'https://a.example');
        $this->monitorFor($b, 'https://b.example');

        (new DispatchInsights($a->id))->handle();

        Bus::assertDispatched(DetectOrphanMonitors::class, fn (DetectOrphanMonitors $job) => $job->teamId === $a->id);

        (new DetectOrphanMonitors($a->id))->handle(app(OrphanMonitorDetector::class));

        $this->assertSame(1, Insight::withoutGlobalScopes()->where('team_id', $a->id)->count());
        $this->assertSame(0, Insight::withoutGlobalScopes()->where('team_id', $b->id)->count());
    }

    public function test_kpi_run_restricted_to_a_team_ignores_other_teams(): void
    {
        $a = Team::factory()->create();
        $b = Team::factory()->create();
        $this->monitorFor($a, 'https://a.example');
        $this->monitorFor($b, 'https://b.example');

        $collector = Mockery::mock(KpiCollector::class);
        $collector->shouldReceive('siteNameFromUrl')->andReturn('a.example');
        $collector->shouldReceive('collectForMonitor')->once()
            ->withArgs(fn (Monitor $m) => $m->team_id === $a->id)
            ->andReturn([]);

        (new DispatchKpiCollection($a->id))->handle(
            $collector,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );
    }
}
