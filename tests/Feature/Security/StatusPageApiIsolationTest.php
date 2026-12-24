<?php

namespace Tests\Feature\Security;

use App\Models\Monitor;
use App\Models\StatusPage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StatusPageApiIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_api_does_not_expose_monitor_url_or_headers(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'name' => 'Main site',
            'url' => 'https://internal.example/secret-path',
            'keyword' => 'needle',
            'request_headers' => ['Authorization' => 'Bearer topsecret'],
        ]);
        $page = StatusPage::factory()->create(['team_id' => $team->id, 'slug' => 'public-page', 'is_active' => true]);
        $page->monitors()->sync([$monitor->id => ['sort_order' => 0]]);

        $response = $this->getJson('/api/status-pages/public/public-page');

        $response->assertOk();
        $response->assertJsonPath('data.monitors.0.name', 'Main site');
        $raw = $response->getContent();
        $this->assertStringNotContainsString('topsecret', $raw);
        $this->assertStringNotContainsString('secret-path', $raw);
        $this->assertStringNotContainsString('needle', $raw);
        $this->assertArrayNotHasKey('url', $response->json('data.monitors.0'));
        $this->assertArrayNotHasKey('request_headers', $response->json('data.monitors.0'));
    }

    public function test_cannot_attach_another_teams_monitor_on_create(): void
    {
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $foreign = Monitor::factory()->for(Team::factory()->create())->create();

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/status-pages', [
            'name' => 'Mine',
            'theme' => 'dark',
            'monitors' => [$foreign->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('monitors.0');
    }

    public function test_own_monitor_and_auto_theme_are_still_accepted(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $monitor = Monitor::factory()->for($team)->create();

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/status-pages', [
            'name' => 'Mine',
            'slug' => 'mine-auto',
            'theme' => 'auto',
            'monitors' => [$monitor->id],
        ])->assertCreated();

        $this->getJson('/api/status-pages/public/mine-auto')
            ->assertOk()
            ->assertJsonPath('data.theme', 'auto')
            ->assertJsonPath('data.monitors.0.id', $monitor->id);
    }

    public function test_cannot_attach_another_teams_monitor_on_update(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $page = StatusPage::factory()->create(['team_id' => $team->id]);
        $foreign = Monitor::factory()->for(Team::factory()->create())->create();

        Sanctum::actingAs($user, ['*']);

        $this->putJson("/api/status-pages/{$page->id}", ['monitors' => [$foreign->id]])
            ->assertUnprocessable();
    }
}
