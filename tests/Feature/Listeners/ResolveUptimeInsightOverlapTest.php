<?php

namespace Tests\Feature\Listeners;

use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Enums\InsightType;
use App\Enums\MonitorType;
use App\Events\IncidentConfirmed;
use App\Events\IncidentResolved;
use App\Listeners\CreateUptimeInsight;
use App\Listeners\ResolveUptimeInsight;
use App\Models\FunctionalCheck;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ResolveUptimeInsightOverlapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    public function test_resolving_one_incident_keeps_the_insight_open_while_another_is_active(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create([
            'team_id' => $team->id,
            'type' => MonitorType::HTTP->value,
            'url' => 'https://example.com',
        ]);

        $downIncident = MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'started_at' => now()->subMinutes(10),
            'cause' => IncidentCause::TIMEOUT,
            'severity' => IncidentSeverity::CRITICAL,
            'resolved_at' => null,
        ]);

        $functionalCheck = FunctionalCheck::factory()->create([
            'monitor_id' => $monitor->id,
            'name' => 'Sitemap freshness',
        ]);

        $functionalIncident = MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'started_at' => now()->subMinutes(5),
            'cause' => IncidentCause::FUNCTIONAL,
            'severity' => IncidentSeverity::CRITICAL,
            'functional_check_id' => $functionalCheck->id,
            'resolved_at' => null,
        ]);

        (new CreateUptimeInsight)->handle(new IncidentConfirmed($downIncident));
        (new CreateUptimeInsight)->handle(new IncidentConfirmed($functionalIncident));

        $insight = Insight::withoutGlobalScopes()
            ->where('monitor_id', $monitor->id)
            ->where('type', InsightType::UPTIME_INCIDENT->value)
            ->whereNull('acknowledged_at')
            ->first();

        $this->assertNotNull($insight);

        $downIncident->resolve();
        (new ResolveUptimeInsight)->handle(new IncidentResolved($downIncident));

        $this->assertNull($insight->fresh()->acknowledged_at, 'Insight must stay open while the functional incident is still active.');

        $functionalIncident->resolve();
        (new ResolveUptimeInsight)->handle(new IncidentResolved($functionalIncident));

        $this->assertNotNull($insight->fresh()->acknowledged_at, 'Insight must close once no incident remains open.');
    }
}
