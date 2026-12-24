<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\IncidentCause;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IncidentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_link_to_one_incident_brings_it_to_the_first_page(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create();
        $oldest = MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subDays(3)]);
        MonitorIncident::factory()->count(30)->create(['monitor_id' => $monitor->id]);

        $this->actingAs($user)->get("/incidents?incident={$oldest->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('incidents.data', 25)
                ->where('incidents.data.0.id', $oldest->id)
            );
    }

    public function test_index_carries_a_human_readable_cause_label_for_every_incident(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create();

        // Multi-word cause: a plain str_replace('_', ' ', ...) only swaps the
        // first underscore and used to render "failed smoke_test".
        MonitorIncident::factory()->resolved()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::FAILED_SMOKE_TEST,
        ]);

        $this->actingAs($user)
            ->get(route('incidents.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incidents/Index')
                ->where('incidents.data.0.cause_label', 'Post-deploy smoke test failed')
            );
    }

    public function test_index_lists_ongoing_incidents_first_unless_a_sort_is_asked(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create();

        $recentlyFixed = MonitorIncident::factory()->resolved()->for($monitor)->create(['started_at' => now()->subHour()]);
        $stillOpen = MonitorIncident::factory()->for($monitor)->create(['started_at' => now()->subDays(3)]);

        $this->actingAs($user)
            ->get(route('incidents.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('incidents.data.0.id', $stillOpen->id)
                ->where('incidents.data.1.id', $recentlyFixed->id)
            );

        $this->actingAs($user)
            ->get(route('incidents.index', ['sort' => 'started_at', 'dir' => 'desc']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('incidents.data.0.id', $recentlyFixed->id)
                ->where('incidents.data.1.id', $stillOpen->id)
            );
    }
}
