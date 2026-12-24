<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Jobs\ReemitDownAlertsAfterDeployWindow;
use App\Jobs\RunPostDeploySmokeTests;
use App\Models\DeployEvent;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DeployFailedSmokeTestsNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeployHookControllerTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(): array
    {
        return [
            'applicationId' => 'fr-example-shop',
            'applicationName' => 'example-shop FR',
            'commitSha' => 'abc123def456',
            'deployedAt' => now()->toISOString(),
            'status' => 'success',
        ];
    }

    public function test_webhook_with_missing_secret_returns_401(): void
    {
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $response = $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload());

        $response->assertStatus(401);
    }

    public function test_webhook_with_wrong_secret_returns_401(): void
    {
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $response = $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'wrong-secret']
        );

        $response->assertStatus(401);
    }

    public function test_webhook_with_valid_secret_creates_deploy_event(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $response = $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'valid-secret']
        );

        $response->assertStatus(200);
        $this->assertDatabaseHas('deploy_events', [
            'application_id' => 'fr-example-shop',
            'application_name' => 'example-shop FR',
            'commit_sha' => 'abc123def456',
            'smoke_test_status' => 'pending',
        ]);
    }

    public function test_webhook_with_valid_secret_dispatches_smoke_test_job(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'valid-secret']
        );

        Queue::assertPushed(RunPostDeploySmokeTests::class, function (RunPostDeploySmokeTests $job): bool {
            return $job->deployEvent->application_id === 'fr-example-shop';
        });
    }

    public function test_webhook_dispatches_smoke_test_job_with_warmup_delay(): void
    {
        $this->freezeTime();
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'valid-secret']
        );

        Queue::assertPushed(RunPostDeploySmokeTests::class, function (RunPostDeploySmokeTests $job): bool {
            return $job->delay !== null
                && now()->diffInSeconds($job->delay, false) > 25
                && now()->diffInSeconds($job->delay, false) <= 30;
        });
    }

    public function test_webhook_returns_deploy_event_id(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $response = $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'valid-secret']
        );

        $response->assertStatus(200)->assertJsonStructure(['id']);
        $this->assertNotNull($response->json('id'));
    }

    public function test_webhook_missing_application_id_returns_422(): void
    {
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $payload = $this->validPayload();
        unset($payload['applicationId'], $payload['applicationName']);

        $response = $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $payload,
            ['X-Dokploy-Secret' => 'valid-secret']
        );

        $response->assertStatus(422);
    }

    public function test_webhook_with_empty_secret_config_returns_401(): void
    {
        config()->set('services.dokploy.webhook_secret', null);

        $response = $this->postJson(
            route('api.deploy-hooks.dokploy'),
            $this->validPayload(),
            ['X-Dokploy-Secret' => 'any-secret']
        );

        // Empty config means we reject all requests
        $response->assertStatus(401);
    }

    public function test_deploy_hook_silences_monitors_for_linked_site(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        config()->set('monitoring.deploy_silence_minutes', 10);
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['dokploy_app_id' => 'fr-example-shop']);
        $monitor = Monitor::factory()->for($team)->for($site)->create();
        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret']);
        $monitor->refresh();
        $this->assertNotNull($monitor->deploying_until);
        $this->assertTrue($monitor->deploying_until->isFuture());
    }

    public function test_deploy_hook_schedules_down_alert_reemission_for_the_end_of_the_window(): void
    {
        $this->freezeTime();
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        config()->set('monitoring.deploy_silence_minutes', 10);
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['dokploy_app_id' => 'fr-example-shop']);
        $monitor = Monitor::factory()->for($team)->for($site)->create();
        $otherMonitor = Monitor::factory()->for($team)->create();

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret']);

        Queue::assertPushed(ReemitDownAlertsAfterDeployWindow::class, function (ReemitDownAlertsAfterDeployWindow $job) use ($monitor, $otherMonitor): bool {
            return $job->monitorIds === [$monitor->id]
                && ! in_array($otherMonitor->id, $job->monitorIds, true)
                && $job->delay !== null
                && $job->delay->gt(now()->addMinutes(10));
        });
    }

    public function test_deploy_hook_without_linked_monitors_schedules_no_reemission(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret']);

        Queue::assertNotPushed(ReemitDownAlertsAfterDeployWindow::class);
    }

    private function dokployPayload(string $buildLink, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Build Success',
            'message' => 'Build success for application',
            'projectName' => 'Jokes',
            'applicationName' => 'Jokes Example',
            'applicationType' => 'application',
            'buildLink' => $buildLink,
            'timestamp' => '2026-10-26T10:00:00.000Z',
            'date' => '26/10/2026 11:00:00',
            'domains' => 'jokes.example, www.jokes.example',
            'status' => 'success',
            'type' => 'build',
        ], $overrides);
    }

    private function postDokploy(array $payload)
    {
        return $this->postJson(route('api.deploy-hooks.dokploy'), $payload, ['X-Dokploy-Secret' => 'valid-secret']);
    }

    public function test_dokploy_payload_derives_application_id_from_new_build_link_and_silences_site(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['dokploy_app_id' => 'app123', 'dokploy_resource_type' => 'application']);
        $monitor = Monitor::factory()->for($team)->for($site)->create();

        $this->postDokploy($this->dokployPayload('https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments'))
            ->assertStatus(200);

        $this->assertDatabaseHas('deploy_events', [
            'application_id' => 'app123',
            'application_name' => 'Jokes Example',
            'smoke_test_status' => 'pending',
        ]);
        $this->assertTrue($monitor->refresh()->deploying_until->isFuture());
        Queue::assertPushed(RunPostDeploySmokeTests::class);
    }

    public function test_dokploy_payload_supports_old_build_link_shape(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postDokploy($this->dokployPayload('https://dokploy.example/dashboard/project/p1/services/application/oldid9?tab=deployments'))
            ->assertStatus(200);

        $this->assertDatabaseHas('deploy_events', ['application_id' => 'oldid9']);
    }

    public function test_dokploy_compose_build_link_matches_compose_site_only(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $team = Team::factory()->create();
        $compose = Site::factory()->for($team)->create(['dokploy_app_id' => 'cmp1', 'dokploy_resource_type' => 'compose']);
        $application = Site::factory()->for($team)->create(['dokploy_app_id' => 'cmp1', 'dokploy_resource_type' => 'application']);
        $composeMonitor = Monitor::factory()->for($team)->for($compose)->create();
        $applicationMonitor = Monitor::factory()->for($team)->for($application)->create();

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/compose/cmp1?tab=deployments',
            ['applicationType' => 'compose']
        ))->assertStatus(200);

        $this->assertDatabaseHas('deploy_events', ['application_id' => 'cmp1']);
        $this->assertNotNull($composeMonitor->refresh()->deploying_until);
        $this->assertNull($applicationMonitor->refresh()->deploying_until);
    }

    public function test_dokploy_payload_without_build_link_falls_back_to_application_name(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postDokploy($this->dokployPayload('', ['buildLink' => null]))->assertStatus(200);

        $this->assertDatabaseHas('deploy_events', ['application_id' => 'Jokes Example']);
    }

    public function test_dokploy_build_error_is_recorded_as_failed_without_smoke_tests_or_silence(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['dokploy_app_id' => 'app123']);
        $monitor = Monitor::factory()->for($team)->for($site)->create();

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            ['title' => 'Build Error', 'status' => 'error', 'errorMessage' => 'npm run build failed']
        ))->assertStatus(200);

        $event = DeployEvent::where('application_id', 'app123')->firstOrFail();
        $this->assertSame('failed', $event->smoke_test_status->value);
        $this->assertSame('npm run build failed', $event->smoke_test_results[0]['error']);
        $this->assertNull($monitor->refresh()->deploying_until);
        Queue::assertNotPushed(RunPostDeploySmokeTests::class);
        Queue::assertNotPushed(ReemitDownAlertsAfterDeployWindow::class);
    }

    public function test_dokploy_build_error_alerts_admins_once(): void
    {
        Queue::fake();
        Notification::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $admin = User::factory()->admin()->create(['team_id' => Team::factory()->create()->id]);

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            ['title' => 'Build Error', 'status' => 'error', 'errorMessage' => 'npm run build failed']
        ))->assertStatus(200);

        $event = DeployEvent::where('application_id', 'app123')->firstOrFail();
        Notification::assertSentToTimes($admin, DeployFailedSmokeTestsNotification::class, 1);
        Notification::assertSentTo($admin, DeployFailedSmokeTestsNotification::class, fn ($n) => $n->deployEvent->id === $event->id);
    }

    public function test_successful_deploy_webhook_sends_no_failure_alert(): void
    {
        Queue::fake();
        Notification::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        User::factory()->admin()->create(['team_id' => Team::factory()->create()->id]);

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret'])
            ->assertStatus(200);

        Notification::assertNothingSent();
    }

    public function test_dokploy_build_error_never_stores_the_git_token(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $token = 'ghs_FAKE_eyJhbGciOiJIUzI1NiJ9.eyJmYWtlIjoicGF5bG9hZCJ9.c2lnbmF0dXJl';

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            ['status' => 'error', 'errorMessage' => 'Error: git clone --branch main --depth 1  https\://oauth2\:'.$token.'@github.com/Owner/Repo.git /tmp/x']
        ))->assertStatus(200);

        $stored = (string) DB::table('deploy_events')->where('application_id', 'app123')->value('smoke_test_results');
        $this->assertStringNotContainsString('ghs_FAKE', $stored);
        $this->assertStringNotContainsString('eyJhbGci', $stored);
        $this->assertStringContainsString('***@github.com', $stored);
    }

    public function test_dokploy_build_error_redacts_before_truncating(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        // The credentials end after the 500-character cut: truncating first would leave a partial secret.
        $message = str_repeat('x', 480).' https://oauth2:fake-secret-value@github.com/Owner/Repo.git';

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            ['status' => 'error', 'errorMessage' => $message]
        ))->assertStatus(200);

        $stored = (string) DB::table('deploy_events')->where('application_id', 'app123')->value('smoke_test_results');
        $this->assertStringNotContainsString('fake-secret', $stored);
        $this->assertStringNotContainsString('fake-sec', $stored);
    }

    public function test_deploy_event_belongs_to_the_only_team_of_the_instance(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $team = Team::factory()->create();

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret'])
            ->assertStatus(200);

        $this->assertSame($team->id, DeployEvent::where('application_id', 'fr-example-shop')->firstOrFail()->team_id);
    }

    public function test_deploy_event_belongs_to_the_only_team_with_a_site_for_the_dokploy_app(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $owner = Team::factory()->create();
        Team::factory()->create();
        Site::factory()->for($owner)->create(['dokploy_app_id' => 'fr-example-shop']);

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret'])
            ->assertStatus(200);

        $this->assertSame($owner->id, DeployEvent::where('application_id', 'fr-example-shop')->firstOrFail()->team_id);
    }

    public function test_deploy_event_belongs_to_the_only_team_with_a_site_whose_alias_matches(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $owner = Team::factory()->create();
        Team::factory()->create();
        Site::factory()->for($owner)->create(['alias' => 'jokes-example']);

        $this->postDokploy($this->dokployPayload(
            'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            ['applicationName' => 'jokes-example']
        ))->assertStatus(200);

        $this->assertSame($owner->id, DeployEvent::where('application_id', 'app123')->firstOrFail()->team_id);
    }

    public function test_deploy_event_has_no_team_when_two_teams_match(): void
    {
        Queue::fake();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $first = Team::factory()->create();
        $second = Team::factory()->create();
        Site::factory()->for($first)->create(['dokploy_app_id' => 'fr-example-shop']);
        Site::factory()->for($second)->create(['dokploy_app_id' => 'fr-example-shop']);

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->validPayload(), ['X-Dokploy-Secret' => 'valid-secret'])
            ->assertStatus(200);

        $this->assertNull(DeployEvent::where('application_id', 'fr-example-shop')->firstOrFail()->team_id);
    }

    public function test_dokploy_payload_with_secret_but_no_identifier_returns_422(): void
    {
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postDokploy(['status' => 'success'])->assertStatus(422);
    }

    public function test_dokploy_payload_without_secret_returns_401(): void
    {
        config()->set('services.dokploy.webhook_secret', 'valid-secret');

        $this->postJson(route('api.deploy-hooks.dokploy'), $this->dokployPayload('https://x/services/application/a1'))
            ->assertStatus(401);
    }
}
