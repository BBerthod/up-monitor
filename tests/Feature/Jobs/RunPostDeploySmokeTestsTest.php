<?php

namespace Tests\Feature\Jobs;

use App\Enums\SmokeTestStatus;
use App\Jobs\RunPostDeploySmokeTests;
use App\Models\DeployEvent;
use App\Models\Site;
use App\Models\SmokeTestConfig;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DeployFailedSmokeTestsNotification;
use App\Notifications\DeployPassedNotification;
use App\Services\DeployFailureAlerter;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class RunPostDeploySmokeTestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Transient-failure retries wait 45 s between passes: never really sleep in tests.
        Sleep::fake();
    }

    private function makeDeployEvent(string $applicationId = 'fr-example-shop'): DeployEvent
    {
        return DeployEvent::create([
            'application_id' => $applicationId,
            'application_name' => 'example-shop FR',
            'commit_sha' => 'abc1234',
            'deployed_at' => now(),
            'smoke_test_status' => 'pending',
        ]);
    }

    private function makeAdmin(): User
    {
        $team = Team::factory()->create();

        return User::factory()->admin()->create(['team_id' => $team->id]);
    }

    private function makeSmokeTestConfig(string $applicationId, array $tests): SmokeTestConfig
    {
        return SmokeTestConfig::create([
            'application_id' => $applicationId,
            'application_name' => 'example-shop FR',
            'tests' => $tests,
            'is_active' => true,
        ]);
    }

    public function test_internal_url_is_never_requested_and_fails_the_event(): void
    {
        Queue::fake();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'http://169.254.169.254/latest/meta-data/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        $reached = false;
        Http::fake(function () use (&$reached) {
            $reached = true;

            return Http::response('OK', 200);
        });

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $this->assertFalse($reached);
        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);
        // A refused URL is not transient: it is not retried over the startup window.
        $this->assertSame(1, $deployEvent->smoke_test_results[0]['attempts']);
        Sleep::assertNeverSlept();
    }

    public function test_all_tests_pass_marks_event_as_passed(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::response('OK', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
        $this->assertNotNull($deployEvent->smoke_test_results);
        $this->assertTrue($deployEvent->smoke_test_results[0]['passed']);

        Notification::assertNotSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_keyword_mismatch_marks_test_as_failed(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'expected_keyword' => 'MissingKeyword', 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::response('Page content without keyword', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);
        $this->assertFalse($deployEvent->smoke_test_results[0]['passed']);

        Notification::assertSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_wrong_status_code_marks_test_as_failed(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::response('Internal Server Error', 500),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);

        Notification::assertSentTo($admin, DeployFailedSmokeTestsNotification::class, function (DeployFailedSmokeTestsNotification $n) use ($deployEvent): bool {
            return $n->deployEvent->id === $deployEvent->id;
        });
    }

    public function test_no_config_found_marks_event_as_passed(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent('unknown-app');

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);

        Notification::assertNotSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_event_without_team_stays_pending_on_multi_team_instance_without_config(): void
    {
        Queue::fake();
        Notification::fake();
        Http::fake();
        $this->makeAdmin();
        Team::factory()->create();

        $deployEvent = $this->makeDeployEvent('app-example');

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertNull($deployEvent->team_id);
        $this->assertEquals(SmokeTestStatus::PENDING, $deployEvent->smoke_test_status);
        $this->assertNull($deployEvent->smoke_test_results);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_event_without_team_stays_pending_on_multi_team_instance_with_config_without_team(): void
    {
        Queue::fake();
        Notification::fake();
        Http::fake();
        $this->makeAdmin();
        Team::factory()->create();

        $deployEvent = $this->makeDeployEvent('app-example');
        SmokeTestConfig::create([
            'team_id' => null, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/', 'expected_status' => 200]], 'is_active' => true,
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertNull($deployEvent->team_id);
        $this->assertEquals(SmokeTestStatus::PENDING, $deployEvent->smoke_test_status);
        $this->assertNull($deployEvent->smoke_test_results);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_inactive_config_is_ignored_and_marks_event_as_passed(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        SmokeTestConfig::create([
            'application_id' => 'fr-example-shop',
            'application_name' => 'example-shop FR',
            'tests' => [
                ['url' => 'https://example.com/', 'expected_status' => 200],
            ],
            'is_active' => false,
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
    }

    public function test_partial_failure_marks_event_as_failed_and_notifies_admins(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
            ['url' => 'https://example.com/broken', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com' => Http::response('OK', 200),
            'example.com/broken' => Http::response('Error', 503),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);

        $results = $deployEvent->smoke_test_results;
        $this->assertCount(2, $results);

        Notification::assertSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_all_tests_pass_notifies_admins(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::response('OK', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        Notification::assertSentTo($admin, \App\Notifications\DeployPassedNotification::class);
    }

    public function test_transient_502_then_200_passes_without_notifying(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/sitemap.xml', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::sequence()
                ->push('Bad Gateway', 502)
                ->push('OK', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
        $this->assertTrue($deployEvent->smoke_test_results[0]['passed']);
        $this->assertSame(2, $deployEvent->smoke_test_results[0]['attempts']);
        Sleep::assertSleptTimes(1);
        Notification::assertNotSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_persistent_502_fails_after_five_attempts_and_notifies_admins(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/sitemap.xml', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::response('Bad Gateway', 502),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);
        $this->assertSame(5, $deployEvent->smoke_test_results[0]['attempts']);
        $this->assertSame(502, $deployEvent->smoke_test_results[0]['status_code']);
        Sleep::assertSleptTimes(4);
        Notification::assertSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_404_is_transient_until_the_router_is_registered(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/*' => Http::sequence()
                ->push('404 page not found', 404)
                ->push('Unavailable', 503)
                ->push('OK', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
        $this->assertSame(3, $deployEvent->smoke_test_results[0]['attempts']);
        Sleep::assertSleptTimes(2);
        Notification::assertNotSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_persistent_404_covers_the_whole_window_then_alerts_once(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/missing', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake(['example.com/*' => Http::response('Not Found', 404)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->smoke_test_status);
        $this->assertSame(5, $deployEvent->smoke_test_results[0]['attempts']);
        // 4 waits of 45 s after the 30 s warm-up: last pass at t+210 s, window of 3.5 min.
        Sleep::assertSleptTimes(4);
        Sleep::assertSequence(array_fill(0, 4, Sleep::for(45)->seconds()));
        Notification::assertSentToTimes($admin, DeployFailedSmokeTestsNotification::class, 1);
    }

    public function test_connection_exception_then_success_passes_without_alert(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('cURL error 7: Failed to connect');
            }

            return Http::response('OK', 200);
        });

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $deployEvent->refresh();
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
        $this->assertSame(2, $deployEvent->smoke_test_results[0]['attempts']);
        Notification::assertNotSentTo($admin, DeployFailedSmokeTestsNotification::class);
    }

    public function test_persistent_failure_sends_exactly_one_alert_per_admin(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();
        $other = User::factory()->admin()->create(['team_id' => $admin->team_id]);

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake(['example.com/*' => Http::response('Bad Gateway', 502)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        Notification::assertSentToTimes($admin, DeployFailedSmokeTestsNotification::class, 1);
        Notification::assertSentToTimes($other, DeployFailedSmokeTestsNotification::class, 1);
    }

    public function test_failure_with_no_admin_does_not_crash(): void
    {
        Queue::fake();
        Notification::fake();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake(['example.com/*' => Http::response('Bad Gateway', 502)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->refresh()->smoke_test_status);
        Notification::assertNothingSent();
    }

    public function test_notification_failure_for_one_admin_does_not_block_the_others(): void
    {
        $first = $this->makeAdmin();
        $second = $this->makeAdmin();
        $deployEvent = $this->makeDeployEvent();

        $sent = [];
        $dispatcher = new class($first->id, $sent) implements NotificationDispatcher
        {
            public function __construct(private int $failingId, public array &$sent) {}

            public function send($notifiables, $notification): void
            {
                foreach (Collection::wrap($notifiables) as $notifiable) {
                    if ($notifiable->id === $this->failingId) {
                        throw new RuntimeException('smtp down');
                    }
                    $this->sent[] = $notifiable->id;
                }
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                $this->send($notifiables, $notification);
            }
        };
        $this->app->instance(NotificationDispatcher::class, $dispatcher);

        app(DeployFailureAlerter::class)->alert($deployEvent);

        $this->assertSame([$second->id], $sent);
    }

    public function test_failed_hook_marks_failed_and_alerts_admins(): void
    {
        Notification::fake();
        $admin = $this->makeAdmin();
        $deployEvent = $this->makeDeployEvent();

        (new RunPostDeploySmokeTests($deployEvent))->failed(new RuntimeException('timed out'));

        $this->assertEquals(SmokeTestStatus::FAILED, $deployEvent->refresh()->smoke_test_status);
        Notification::assertSentToTimes($admin, DeployFailedSmokeTestsNotification::class, 1);
    }

    public function test_handle_then_failed_on_the_same_event_alerts_only_once(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);
        Http::fake(['example.com/*' => Http::response('Bad Gateway', 502)]);

        $job = new RunPostDeploySmokeTests($deployEvent);
        $job->handle();
        $job->failed(new RuntimeException('retry exhausted'));

        Notification::assertSentToTimes($admin, DeployFailedSmokeTestsNotification::class, 1);
    }

    public function test_only_transient_failures_are_retested(): void
    {
        Queue::fake();
        Notification::fake();
        $admin = $this->makeAdmin();

        $deployEvent = $this->makeDeployEvent();
        $this->makeSmokeTestConfig('fr-example-shop', [
            ['url' => 'https://example.com/ok', 'expected_status' => 200, 'timeout_ms' => 3000],
            ['url' => 'https://example.com/flaky', 'expected_status' => 200, 'timeout_ms' => 3000],
        ]);

        Http::fake([
            'example.com/ok' => Http::response('OK', 200),
            'example.com/flaky' => Http::sequence()->push('x', 503)->push('OK', 200),
        ]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $results = $deployEvent->refresh()->smoke_test_results;
        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->smoke_test_status);
        $this->assertSame([1, 2], array_column($results, 'attempts'));
        Http::assertSentCount(3);
    }

    public function test_passed_deploy_only_notifies_the_admins_of_the_event_team(): void
    {
        Queue::fake();
        Notification::fake();
        $owner = Team::factory()->create();
        $ownAdmin = User::factory()->admin()->create(['team_id' => $owner->id]);
        $foreignAdmin = $this->makeAdmin();
        $foreignSuperAdmin = User::factory()->superAdmin()->create(['team_id' => Team::factory()->create()->id]);

        SmokeTestConfig::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/', 'expected_status' => 200]], 'is_active' => true,
        ]);
        $deployEvent = DeployEvent::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'pending',
        ]);

        Http::fake(['example.com/*' => Http::response('OK', 200)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->refresh()->smoke_test_status);
        Notification::assertSentTo($ownAdmin, DeployPassedNotification::class);
        Notification::assertNotSentTo([$foreignAdmin, $foreignSuperAdmin], DeployPassedNotification::class);
    }

    public function test_failed_deploy_only_notifies_the_admins_of_the_event_team(): void
    {
        Notification::fake();
        $owner = Team::factory()->create();
        $ownAdmin = User::factory()->admin()->create(['team_id' => $owner->id]);
        $foreignAdmin = $this->makeAdmin();
        $foreignSuperAdmin = User::factory()->superAdmin()->create(['team_id' => Team::factory()->create()->id]);

        $deployEvent = DeployEvent::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'failed',
        ]);

        app(DeployFailureAlerter::class)->alert($deployEvent);

        Notification::assertSentTo($ownAdmin, DeployFailedSmokeTestsNotification::class);
        Notification::assertNotSentTo([$foreignAdmin, $foreignSuperAdmin], DeployFailedSmokeTestsNotification::class);
    }

    public function test_uses_the_config_of_the_event_team_when_another_team_has_the_same_application_id(): void
    {
        Queue::fake();
        Notification::fake();
        $owner = Team::factory()->create();
        $other = Team::factory()->create();

        // The other team's config is created first: an unscoped first() would pick it.
        SmokeTestConfig::create([
            'team_id' => $other->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/other', 'expected_status' => 200]], 'is_active' => true,
        ]);
        SmokeTestConfig::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/owner', 'expected_status' => 200]], 'is_active' => true,
        ]);
        $deployEvent = DeployEvent::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'pending',
        ]);

        Http::fake(['example.com/*' => Http::response('OK', 200)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $results = $deployEvent->refresh()->smoke_test_results;
        $this->assertCount(1, $results);
        $this->assertSame('https://example.com/owner', $results[0]['url']);
        Http::assertNotSent(fn ($request) => $request->url() === 'https://example.com/other');
    }

    public function test_finds_the_config_keyed_by_the_alias_of_the_event_team_site(): void
    {
        Queue::fake();
        Notification::fake();
        $owner = Team::factory()->create();
        $other = Team::factory()->create();

        // Both teams have a site for the Dokploy app; the other team's comes first.
        Site::factory()->for($other)->create(['dokploy_app_id' => 'app-example', 'alias' => 'other-example']);
        Site::factory()->for($owner)->create(['dokploy_app_id' => 'app-example', 'alias' => 'owner-example']);
        SmokeTestConfig::create([
            'team_id' => $other->id, 'application_id' => 'other-example', 'application_name' => 'Other',
            'tests' => [['url' => 'https://example.com/other', 'expected_status' => 200]], 'is_active' => true,
        ]);
        SmokeTestConfig::create([
            'team_id' => $owner->id, 'application_id' => 'owner-example', 'application_name' => 'Owner',
            'tests' => [['url' => 'https://example.com/owner', 'expected_status' => 200]], 'is_active' => true,
        ]);
        $deployEvent = DeployEvent::create([
            'team_id' => $owner->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'pending',
        ]);

        Http::fake(['example.com/*' => Http::response('OK', 200)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $results = $deployEvent->refresh()->smoke_test_results;
        $this->assertCount(1, $results);
        $this->assertSame('https://example.com/owner', $results[0]['url']);
    }

    public function test_event_without_team_only_uses_configs_without_team(): void
    {
        Queue::fake();
        Notification::fake();
        $team = Team::factory()->create();

        SmokeTestConfig::create([
            'team_id' => $team->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/team', 'expected_status' => 200]], 'is_active' => true,
        ]);
        SmokeTestConfig::create([
            'team_id' => null, 'application_id' => 'app-example', 'application_name' => 'Example',
            'tests' => [['url' => 'https://example.com/unattributed', 'expected_status' => 200]], 'is_active' => true,
        ]);
        $deployEvent = DeployEvent::create([
            'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'pending',
        ]);

        Http::fake(['example.com/*' => Http::response('OK', 200)]);

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $results = $deployEvent->refresh()->smoke_test_results;
        $this->assertCount(1, $results);
        $this->assertSame('https://example.com/unattributed', $results[0]['url']);
    }

    public function test_event_of_a_team_ignores_configs_without_team(): void
    {
        Queue::fake();
        Notification::fake();
        $team = Team::factory()->create();

        $this->makeSmokeTestConfig('app-example', [['url' => 'https://example.com/unattributed', 'expected_status' => 200]]);
        $deployEvent = DeployEvent::create([
            'team_id' => $team->id, 'application_id' => 'app-example', 'application_name' => 'Example',
            'deployed_at' => now(), 'smoke_test_status' => 'pending',
        ]);

        Http::fake();

        (new RunPostDeploySmokeTests($deployEvent))->handle();

        $this->assertEquals(SmokeTestStatus::PASSED, $deployEvent->refresh()->smoke_test_status);
        $this->assertNull($deployEvent->smoke_test_results);
        Http::assertNothingSent();
    }

    public function test_failure_mail_does_not_mention_rollback_and_points_to_dokploy(): void
    {
        $deployEvent = $this->makeDeployEvent();
        $deployEvent->update(['smoke_test_results' => [
            ['url' => 'https://example.com/broken', 'passed' => false, 'error' => 'Expected status 200, got 503'],
        ]]);

        $mail = (new DeployFailedSmokeTestsNotification($deployEvent->refresh()))->toMail(new User);
        $text = $mail->subject.' '.implode(' ', $mail->introLines);

        $this->assertStringNotContainsStringIgnoringCase('rolling back', $text);
        $this->assertStringNotContainsStringIgnoringCase('rollback has been triggered', $text);
        $this->assertStringContainsString('Dokploy', $text);
        $this->assertStringContainsString('https://example.com/broken', $text);
    }
}
