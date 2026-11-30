<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Jobs\RunPostDeploySmokeTests;
use App\Models\DeployEvent;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeployHookMilestoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
    }

    private function deploy(array $overrides = []): void
    {
        $this->postJson(route('api.deploy-hooks.dokploy'), array_merge([
            'applicationId' => 'app-example-1',
            'applicationName' => 'example-shop',
            'commitSha' => 'abc123def456',
            'deployedAt' => '2026-11-09T10:30:00Z',
            'status' => 'success',
        ], $overrides), ['X-Dokploy-Secret' => 'valid-secret'])->assertOk();
    }

    public function test_a_deployment_of_a_site_proposes_one_milestone(): void
    {
        $site = Site::factory()->create(['dokploy_app_id' => 'app-example-1']);

        $this->deploy();

        $milestone = SiteMilestone::withoutGlobalScopes()->sole();
        $event = DeployEvent::sole();
        $this->assertSame($site->id, $milestone->site_id);
        $this->assertSame($site->team_id, $milestone->team_id);
        $this->assertSame(MilestoneOrigin::DEPLOY, $milestone->origin);
        $this->assertSame(MilestoneStatus::PROPOSED, $milestone->status);
        $this->assertSame(MilestoneCategory::TECHNICAL, $milestone->category);
        $this->assertSame('2026-11-09', $milestone->occurred_on->toDateString());
        $this->assertSame('Deploy example-shop (abc123d)', $milestone->title);
        $this->assertSame('abc123def456', $milestone->source);
        $this->assertSame($event->id, $milestone->deploy_event_id);
        Queue::assertPushed(RunPostDeploySmokeTests::class);
    }

    public function test_a_second_deployment_has_its_own_milestone_but_one_event_never_has_two(): void
    {
        Site::factory()->create(['dokploy_app_id' => 'app-example-1']);

        $this->deploy();
        $this->deploy(['commitSha' => 'fff999000111']);

        $this->assertSame(2, SiteMilestone::withoutGlobalScopes()->count());

        $event = DeployEvent::query()->oldest('id')->first();
        $service = app(\App\Services\SiteMilestoneService::class);
        $service->proposeFromDeploy($event);

        $this->assertSame(2, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_a_deployment_without_a_site_creates_nothing(): void
    {
        Site::factory()->create(['dokploy_app_id' => 'another-app']);

        $this->deploy();

        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_a_failed_build_creates_nothing(): void
    {
        Site::factory()->create(['dokploy_app_id' => 'app-example-1']);

        $this->deploy(['status' => 'error', 'errorMessage' => 'boom']);

        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_an_application_shared_by_several_sites_of_a_team_creates_nothing(): void
    {
        $team = Team::factory()->create();
        Site::factory()->count(2)->for($team)->create(['dokploy_app_id' => 'app-example-1']);

        $this->deploy();

        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_the_title_is_redacted_and_truncated(): void
    {
        Site::factory()->create(['dokploy_app_id' => 'app-example-1']);

        $this->deploy(['applicationName' => 'https://user:s3cretvalue@example.com/'.str_repeat('x', 218)]);

        $title = SiteMilestone::withoutGlobalScopes()->sole()->title;
        $this->assertStringNotContainsString('s3cretvalue', $title);
        $this->assertStringContainsString('user:***@', $title);
        $this->assertLessThanOrEqual(255, mb_strlen($title));
        $this->assertStringNotContainsString('abc123d', $title);
    }
}
