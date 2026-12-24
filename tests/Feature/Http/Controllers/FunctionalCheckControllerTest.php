<?php

namespace Tests\Feature\Http\Controllers;

use App\Events\IncidentResolved;
use App\Models\FunctionalCheck;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class FunctionalCheckControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Monitor $monitor;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
        $this->monitor = Monitor::factory()->for($this->team)->create();
    }

    public function test_store_creates_functional_check(): void
    {
        $response = $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->post(
                route('monitors.functional-checks.store', $this->monitor),
                [
                    'name' => 'Page Best Deals',
                    'url' => '/best-deals',
                    'type' => 'content',
                    'rules' => [['type' => 'text_present', 'value' => 'Sale']],
                    'check_interval' => 60,
                ]
            );

        $response->assertRedirect();
        $this->assertDatabaseHas('functional_checks', [
            'monitor_id' => $this->monitor->id,
            'name' => 'Page Best Deals',
        ]);
    }

    public function test_store_requires_authentication(): void
    {
        $response = $this->withoutMiddleware(PreventRequestForgery::class)
            ->post(route('monitors.functional-checks.store', $this->monitor), [
                'name' => 'Test',
                'url' => '/',
                'type' => 'content',
                'rules' => [],
            ]);

        $response->assertRedirect(route('login'));
    }

    public function test_store_rejects_other_team_monitor(): void
    {
        $otherTeam = Team::factory()->create();
        $otherUser = User::factory()->create(['team_id' => $otherTeam->id]);
        $otherMonitor = Monitor::factory()->for($otherTeam)->create();

        $response = $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->post(
                route('monitors.functional-checks.store', $otherMonitor),
                [
                    'name' => 'Test',
                    'url' => '/',
                    'type' => 'content',
                    'rules' => [],
                ]
            );

        $response->assertNotFound();
    }

    public function test_destroy_deletes_functional_check(): void
    {
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor->id]);

        $response = $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->delete(route('monitors.functional-checks.destroy', [$this->monitor, $check]));

        $response->assertRedirect();
        $this->assertDatabaseMissing('functional_checks', ['id' => $check->id]);
    }

    public function test_destroy_resolves_open_incidents_before_deleting(): void
    {
        Event::fake([IncidentResolved::class]);
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor->id]);
        $incident = MonitorIncident::factory()->create([
            'monitor_id' => $this->monitor->id,
            'functional_check_id' => $check->id,
            'resolved_at' => null,
        ]);

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->delete(route('monitors.functional-checks.destroy', [$this->monitor, $check]))
            ->assertRedirect();

        $this->assertNotNull($incident->fresh()->resolved_at);
        Event::assertDispatched(IncidentResolved::class, fn ($e) => $e->incident->id === $incident->id);
    }

    public function test_update_disabling_check_resolves_open_incidents(): void
    {
        Event::fake([IncidentResolved::class]);
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor->id]);
        $incident = MonitorIncident::factory()->create([
            'monitor_id' => $this->monitor->id,
            'functional_check_id' => $check->id,
            'resolved_at' => null,
        ]);

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->put(route('monitors.functional-checks.update', [$this->monitor, $check]), [
                'name' => $check->name,
                'url' => $check->url,
                'type' => $check->type->value,
                'rules' => [['type' => 'text_present', 'value' => 'x']],
                'is_enabled' => false,
            ])
            ->assertRedirect();

        $this->assertNotNull($incident->fresh()->resolved_at);
        Event::assertDispatched(IncidentResolved::class);
    }

    public function test_update_keeping_check_enabled_leaves_incidents_open(): void
    {
        Event::fake([IncidentResolved::class]);
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor->id]);
        $incident = MonitorIncident::factory()->create([
            'monitor_id' => $this->monitor->id,
            'functional_check_id' => $check->id,
            'resolved_at' => null,
        ]);

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->put(route('monitors.functional-checks.update', [$this->monitor, $check]), [
                'name' => 'Renamed',
                'url' => $check->url,
                'type' => $check->type->value,
                'rules' => [['type' => 'text_present', 'value' => 'x']],
            ])
            ->assertRedirect();

        $this->assertNull($incident->fresh()->resolved_at);
        Event::assertNotDispatched(IncidentResolved::class);
    }

    public function test_run_now_dispatches_job(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $check = FunctionalCheck::factory()->create(['monitor_id' => $this->monitor->id]);

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->actingAs($this->user)
            ->post(route('monitors.functional-checks.run-now', [$this->monitor, $check]));

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunFunctionalCheck::class);
    }
}
