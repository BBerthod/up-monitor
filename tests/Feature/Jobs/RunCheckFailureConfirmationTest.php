<?php

namespace Tests\Feature\Jobs;

use App\DTOs\CheckResult;
use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\MonitorMethod;
use App\Jobs\Notifications\SendEmailNotification;
use App\Jobs\RunCheck;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\CheckService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class RunCheckFailureConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEOUT_ERROR = 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received';

    private const REFUSED_ERROR = 'cURL error 7: Failed to connect to example.com port 80: Connection refused';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'monitoring.availability_confirmation.retries' => 2,
            'monitoring.availability_confirmation.delay_seconds' => 10,
        ]);
    }

    public function test_failure_then_success_records_up_without_incident_or_notification(): void
    {
        Queue::fake();
        $log = Log::spy();
        $monitor = $this->monitorWithChannel();

        Http::fake(['example.com*' => Http::sequence()
            ->push('Server Error', 500)
            ->push('OK', 200)]);

        $this->runAttempt($monitor, 0);

        $this->assertSame(0, MonitorCheck::where('monitor_id', $monitor->id)->count(), 'An unconfirmed failure is not recorded');
        Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->monitor->is($monitor)
            && $job->confirmationAttempt === 1
            && $job->delay === 10);

        $this->runAttempt($monitor, 1);

        $check = MonitorCheck::where('monitor_id', $monitor->id)->sole();
        $this->assertSame(CheckStatus::UP, $check->status);
        $this->assertSame(0, MonitorIncident::where('monitor_id', $monitor->id)->count());
        Queue::assertNotPushed(SendEmailNotification::class);
        Queue::assertPushed(RunCheck::class, 1);
        $log->shouldHaveReceived('info')
            ->with('RunCheck: availability failure not confirmed, monitor recorded up', Mockery::on(
                fn (array $context): bool => $context['monitor_id'] === $monitor->id && $context['attempt'] === 1
            ))
            ->once();
    }

    public function test_failure_on_every_attempt_opens_one_incident_and_notifies_once(): void
    {
        Queue::fake();
        $monitor = $this->monitorWithChannel();

        Http::fake(['example.com*' => Http::sequence()
            ->pushFailedConnection(self::TIMEOUT_ERROR)
            ->pushFailedConnection(self::TIMEOUT_ERROR)
            ->pushFailedConnection(self::REFUSED_ERROR)]);

        $this->runAttempt($monitor, 0);
        $this->runAttempt($monitor, 1);

        $this->assertSame(0, MonitorIncident::where('monitor_id', $monitor->id)->count(), 'No incident before the last attempt');
        Queue::assertNotPushed(SendEmailNotification::class);

        $this->runAttempt($monitor, 2);

        Queue::assertPushed(RunCheck::class, 2);
        $check = MonitorCheck::where('monitor_id', $monitor->id)->sole();
        $this->assertSame(CheckStatus::DOWN, $check->status);

        $incident = MonitorIncident::where('monitor_id', $monitor->id)->sole();
        $this->assertNull($incident->resolved_at);
        $this->assertSame(IncidentCause::ERROR, $incident->cause);
        $this->assertSame('connection_refused', $incident->network_error_detail['type']);
        $this->assertSame(7, $incident->network_error_detail['errno']);
        Queue::assertPushed(SendEmailNotification::class, 1);
    }

    public function test_monitor_already_down_records_the_failure_without_re_checking(): void
    {
        Queue::fake();
        $monitor = $this->monitorWithChannel(['alert_after_failures' => 3]);

        MonitorCheck::create([
            'monitor_id' => $monitor->id,
            'status' => CheckStatus::DOWN,
            'response_time_ms' => 120,
            'status_code' => 500,
            'checked_at' => now()->subMinute(),
        ]);
        $incident = MonitorIncident::create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::STATUS_CODE,
            'started_at' => now()->subMinute(),
        ]);

        Http::fake(['example.com*' => Http::response('Server Error', 500)]);

        $this->runAttempt($monitor, 0);

        Queue::assertNotPushed(RunCheck::class);
        $this->assertSame(2, MonitorCheck::where('monitor_id', $monitor->id)->where('status', CheckStatus::DOWN)->count());
        $this->assertSame([$incident->id], MonitorIncident::where('monitor_id', $monitor->id)->pluck('id')->all());
        $this->assertNull($incident->fresh()->resolved_at);
        Queue::assertNotPushed(SendEmailNotification::class);
    }

    public function test_retry_count_and_delay_come_from_the_config(): void
    {
        config([
            'monitoring.availability_confirmation.retries' => 1,
            'monitoring.availability_confirmation.delay_seconds' => 30,
        ]);
        Queue::fake();
        $monitor = $this->monitorWithChannel();

        Http::fake(['example.com*' => Http::response('Server Error', 500)]);

        $this->runAttempt($monitor, 0);

        Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->confirmationAttempt === 1 && $job->delay === 30);

        $this->runAttempt($monitor, 1);

        Queue::assertPushed(RunCheck::class, 1);
        $this->assertSame(1, MonitorIncident::where('monitor_id', $monitor->id)->count());
    }

    public function test_zero_retries_disables_the_confirmation(): void
    {
        config(['monitoring.availability_confirmation.retries' => 0]);
        Queue::fake();
        $monitor = $this->monitorWithChannel();

        Http::fake(['example.com*' => Http::response('Server Error', 500)]);

        $this->runAttempt($monitor, 0);

        Queue::assertNotPushed(RunCheck::class);
        $this->assertSame(1, MonitorIncident::where('monitor_id', $monitor->id)->count());
        Queue::assertPushed(SendEmailNotification::class, 1);
    }

    public function test_re_check_runs_through_the_queue_despite_the_scheduled_check_unique_lock(): void
    {
        $monitor = $this->monitorWithChannel();

        Http::fake(['example.com*' => Http::sequence()
            ->push('Server Error', 500)
            ->push('OK', 200)]);

        // Sync queue: the re-check runs inside the first job, while its unique lock is held.
        RunCheck::dispatch($monitor);

        Http::assertSentCount(2);
        $this->assertSame(CheckStatus::UP, MonitorCheck::where('monitor_id', $monitor->id)->sole()->status);
        $this->assertSame(0, MonitorIncident::where('monitor_id', $monitor->id)->count());
    }

    public function test_re_check_of_a_paused_monitor_does_nothing(): void
    {
        Queue::fake();
        $monitor = $this->monitorWithChannel();
        $monitor->update(['is_active' => false]);

        Http::fake(['example.com*' => Http::response('Server Error', 500)]);

        $this->runAttempt($monitor, 1);

        Http::assertNothingSent();
        $this->assertSame(0, MonitorCheck::where('monitor_id', $monitor->id)->count());
        Queue::assertNotPushed(RunCheck::class);
    }

    public function test_only_http_monitors_are_confirmed(): void
    {
        $failure = new CheckResult(status: CheckStatus::DOWN, cause: IncidentCause::ERROR);
        $service = app(CheckService::class);

        $this->assertTrue($service->shouldConfirmFailure(Monitor::factory()->create(), $failure, 0));
        $this->assertFalse($service->shouldConfirmFailure(Monitor::factory()->ping()->create(), $failure, 0));
        $this->assertFalse($service->shouldConfirmFailure(Monitor::factory()->port()->create(), $failure, 0));
        $this->assertFalse($service->shouldConfirmFailure(Monitor::factory()->dns()->create(), $failure, 0));
    }

    private function monitorWithChannel(array $attributes = []): Monitor
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(array_merge([
            'url' => 'http://example.com',
            'method' => MonitorMethod::GET,
            'expected_status_code' => 200,
            'keyword' => null,
            'alert_after_failures' => 1,
        ], $attributes));

        $channel = NotificationChannel::factory()->for($team)->create(['is_active' => true]);
        $monitor->notificationChannels()->attach($channel);

        return $monitor;
    }

    private function runAttempt(Monitor $monitor, int $attempt): void
    {
        (new RunCheck($monitor->fresh(), $attempt))->handle(app(CheckService::class));
    }
}
