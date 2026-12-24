<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\IncidentCause;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncidentExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_export_writes_the_cause_value(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create(['name' => 'Example monitor', 'url' => 'https://example.com']);

        MonitorIncident::factory()->resolved()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::FAILED_SMOKE_TEST,
        ]);

        $response = $this->actingAs($user)->get(route('incidents.export', ['format' => 'csv']));

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('Monitor,Type,Status,Cause,Started,Resolved,Duration (seconds)', $content);
        $this->assertStringContainsString('Example monitor', $content);
        $this->assertStringContainsString(IncidentCause::FAILED_SMOKE_TEST->value, $content);
        $this->assertStringContainsString('resolved', $content);
    }
}
