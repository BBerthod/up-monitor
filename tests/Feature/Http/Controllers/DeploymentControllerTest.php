<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\DeployEvent;
use App\Models\Site;
use App\Models\SmokeTestConfig;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeploymentControllerTest extends TestCase
{
    use RefreshDatabase;

    private Team $teamA;

    private Team $teamB;

    private User $userA;

    private User $userB;

    private DeployEvent $eventA;

    private DeployEvent $eventB;

    private DeployEvent $eventUnattributed;

    private SmokeTestConfig $configA;

    private SmokeTestConfig $configB;

    private SmokeTestConfig $configUnattributed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teamA = Team::factory()->create();
        $this->teamB = Team::factory()->create();
        $this->userA = User::factory()->create(['team_id' => $this->teamA->id]);
        $this->userB = User::factory()->create(['team_id' => $this->teamB->id]);

        $this->eventA = $this->event($this->teamA->id, 'app-example-a');
        $this->eventB = $this->event($this->teamB->id, 'app-example-b');
        $this->eventUnattributed = $this->event(null, 'app-example-unattributed');

        // Same application_id in both teams: each team has its own configuration.
        $this->configA = $this->config($this->teamA->id, 'app-example', 'https://example.com/a');
        $this->configB = $this->config($this->teamB->id, 'app-example', 'https://example.com/b');
        $this->configUnattributed = $this->config(null, 'app-example-unattributed', 'https://example.com/unattributed');
    }

    private function event(?int $teamId, string $applicationId): DeployEvent
    {
        return DeployEvent::create([
            'team_id' => $teamId,
            'application_id' => $applicationId,
            'application_name' => 'Example',
            'deployed_at' => now()->subHour(),
            'smoke_test_status' => 'passed',
        ]);
    }

    private function config(?int $teamId, string $applicationId, string $url): SmokeTestConfig
    {
        return SmokeTestConfig::create([
            'team_id' => $teamId,
            'application_id' => $applicationId,
            'application_name' => 'Example',
            'tests' => [['url' => $url, 'expected_status' => 200]],
            'is_active' => true,
        ]);
    }

    private function payload(string $applicationId, string $url): array
    {
        return [
            'application_id' => $applicationId,
            'application_name' => 'Example saved',
            'tests' => [['url' => $url, 'expected_status' => 200]],
            'is_active' => true,
        ];
    }

    public function test_index_only_shows_the_team_events_and_configs(): void
    {
        $this->actingAs($this->userA)
            ->get(route('deployments.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Deployments/Index')
                ->has('deployEvents.data', 1)
                ->where('deployEvents.data.0.id', $this->eventA->id)
                ->has('smokeTestConfigs', 1)
                ->where('smokeTestConfigs.0.id', $this->configA->id)
                ->where('applicationIds', ['app-example-a']));
    }

    public function test_index_filter_cannot_reach_another_team_events(): void
    {
        $this->actingAs($this->userA)
            ->get(route('deployments.index', ['application_id' => 'app-example-b']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('deployEvents.data', 0));
    }

    public function test_store_updates_the_team_config_without_touching_the_other_team_one(): void
    {
        $this->actingAs($this->userA)
            ->from(route('deployments.index'))
            ->post(route('deployments.smoke-test-configs.store'), $this->payload('app-example', 'https://example.com/a-updated'))
            ->assertRedirect(route('deployments.index'));

        $this->assertSame('https://example.com/a-updated', $this->configA->refresh()->tests[0]['url']);
        $this->assertSame('https://example.com/b', $this->configB->refresh()->tests[0]['url']);
        $this->assertSame('Example', $this->configB->application_name);
        $this->assertSame(2, SmokeTestConfig::where('application_id', 'app-example')->count());
    }

    public function test_store_creates_a_distinct_config_when_only_another_team_has_the_application_id(): void
    {
        $this->configA->delete();

        $this->actingAs($this->userA)
            ->from(route('deployments.index'))
            ->post(route('deployments.smoke-test-configs.store'), $this->payload('app-example', 'https://example.com/a-new'))
            ->assertRedirect(route('deployments.index'));

        $created = SmokeTestConfig::where('team_id', $this->teamA->id)->where('application_id', 'app-example')->firstOrFail();
        $this->assertNotSame($this->configB->id, $created->id);
        $this->assertSame('https://example.com/a-new', $created->tests[0]['url']);
        $this->assertSame('https://example.com/b', $this->configB->refresh()->tests[0]['url']);
        $this->assertSame($this->teamB->id, $this->configB->team_id);
    }

    public function test_destroy_deletes_the_team_config(): void
    {
        $this->actingAs($this->userA)
            ->from(route('deployments.index'))
            ->delete(route('deployments.smoke-test-configs.destroy', $this->configA))
            ->assertRedirect(route('deployments.index'));

        $this->assertModelMissing($this->configA);
        $this->assertModelExists($this->configB);
    }

    public function test_destroy_of_another_team_config_is_not_found(): void
    {
        $this->actingAs($this->userA)
            ->delete(route('deployments.smoke-test-configs.destroy', $this->configB))
            ->assertNotFound();

        $this->assertModelExists($this->configB);
    }

    public function test_destroy_of_an_unattributed_config_is_not_found(): void
    {
        $this->actingAs($this->userA)
            ->delete(route('deployments.smoke-test-configs.destroy', $this->configUnattributed))
            ->assertNotFound();

        $this->assertModelExists($this->configUnattributed);
    }

    public function test_user_without_team_is_forbidden(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->get(route('deployments.index'))->assertForbidden();
        $this->actingAs($user)
            ->post(route('deployments.smoke-test-configs.store'), $this->payload('app-example-unattributed', 'https://example.com/x'))
            ->assertForbidden();
        $this->actingAs($user)
            ->delete(route('deployments.smoke-test-configs.destroy', $this->configUnattributed))
            ->assertForbidden();

        $this->assertModelExists($this->configUnattributed);
        $this->assertSame('https://example.com/unattributed', $this->configUnattributed->refresh()->tests[0]['url']);
    }

    public function test_claiming_another_team_dokploy_app_gives_no_access_to_its_deployments(): void
    {
        // Team A owns the app; team B creates a site carrying the same Dokploy id.
        Site::factory()->for($this->teamA)->create(['dokploy_app_id' => 'app-example-a']);
        Site::factory()->for($this->teamB)->create(['dokploy_app_id' => 'app-example-a']);
        $configOfA = $this->config($this->teamA->id, 'app-example-a', 'https://example.com/a-app');

        $this->actingAs($this->userB)
            ->get(route('deployments.index', ['application_id' => 'app-example-a']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('deployEvents.data', 0)
                ->where('applicationIds', ['app-example-b'])
                ->has('smokeTestConfigs', 1)
                ->where('smokeTestConfigs.0.id', $this->configB->id));

        $this->actingAs($this->userB)
            ->from(route('deployments.index'))
            ->post(route('deployments.smoke-test-configs.store'), $this->payload('app-example-a', 'https://example.com/b-claim'))
            ->assertRedirect(route('deployments.index'));
        $this->assertSame('https://example.com/a-app', $configOfA->refresh()->tests[0]['url']);
        $this->assertSame($this->teamA->id, $configOfA->team_id);

        $this->actingAs($this->userB)
            ->delete(route('deployments.smoke-test-configs.destroy', $configOfA))
            ->assertNotFound();
        $this->assertModelExists($configOfA);
        $this->assertModelExists($this->eventA);
    }
}
