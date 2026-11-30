<?php

namespace Tests\Feature\Services;

use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Events\IncidentCreated;
use App\Events\IncidentResolved;
use App\Jobs\Notifications\SendEmailNotification;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Services\CheckService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckServiceIncidentContinuityTest extends TestCase
{
    use RefreshDatabase;

    private int $statusCode = 500;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        Cache::flush();
        Queue::fake();
        Event::fake([IncidentCreated::class, IncidentResolved::class]);
        Http::fake(fn () => Http::response('', $this->statusCode));

        do {
            $ip = fake()->ipv4();
        } while (! UrlSafetyValidator::isSafe('http://'.$ip));

        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => $ip]] : []);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_down_check_after_hard_cap_creates_new_incident_and_alert(): void
    {
        $monitor = $this->monitorWithFailures(4);
        $closed = MonitorIncident::factory()->for($monitor)->create([
            'started_at' => now()->subHours(200),
            'down_notified_at' => now()->subHours(200),
        ]);

        $this->artisan('incidents:resolve-stale', ['--force' => true])->assertExitCode(0);
        $this->assertNotNull($closed->fresh()->resolved_at);
        Event::assertDispatched(IncidentResolved::class, fn ($event) => $event->incident->id === $closed->id);

        $service = app(CheckService::class);
        $service->check($monitor);

        $this->assertSame(1, $monitor->incidents()->whereNull('resolved_at')->count());
        $open = $monitor->incidents()->whereNull('resolved_at')->sole();
        $this->assertNotSame($closed->id, $open->id);
        $this->assertSame(IncidentCause::STATUS_CODE, $open->cause);
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
        Event::assertDispatched(IncidentCreated::class, fn ($event) => $event->incident->id === $open->id);
        Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->id === $open->id);

        $this->travel(1)->minutes();
        $service->check($monitor->fresh());

        $this->assertSame(1, $monitor->incidents()->whereNull('resolved_at')->count());
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
        Queue::assertPushed(SendEmailNotification::class, 1);
    }

    public function test_missing_incident_is_created_before_notification_threshold(): void
    {
        $monitor = $this->monitorWithFailures(1);

        app(CheckService::class)->check($monitor);

        $this->assertSame(1, $monitor->incidents()->whereNull('resolved_at')->count());
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
        Queue::assertNotPushed(SendEmailNotification::class);

        $this->travel(1)->minutes();
        app(CheckService::class)->check($monitor->fresh());

        Queue::assertPushed(SendEmailNotification::class, 1);
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
    }

    #[DataProvider('nonAvailabilityCauses')]
    public function test_flap_reopens_availability_incident_instead_of_newer_functional_incident(IncidentCause $cause): void
    {
        $monitor = $this->monitorWithFailures(0);
        MonitorCheck::factory()->for($monitor)->create(['status' => CheckStatus::UP, 'checked_at' => now()->subMinute()]);
        $availability = MonitorIncident::factory()->for($monitor)->create([
            'started_at' => now()->subMinutes(20),
            'resolved_at' => now()->subMinutes(5),
            'down_notified_at' => now()->subMinutes(20),
        ]);
        $functional = MonitorIncident::factory()->for($monitor)->create([
            'cause' => $cause,
            'resolved_at' => now()->subMinute(),
        ]);

        app(CheckService::class)->check($monitor);

        $this->assertNull($availability->fresh()->resolved_at);
        $this->assertNotNull($functional->fresh()->resolved_at);
        $this->assertSame(2, $monitor->incidents()->count());
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
        Event::assertDispatched(IncidentCreated::class, fn ($event) => $event->incident->id === $availability->id);
        Queue::assertNotPushed(SendEmailNotification::class);
    }

    public function test_open_functional_incident_does_not_hide_missing_availability_incident(): void
    {
        $monitor = $this->monitorWithFailures(4);
        $functional = MonitorIncident::factory()->for($monitor)->create(['cause' => IncidentCause::FUNCTIONAL]);

        app(CheckService::class)->check($monitor);

        $this->assertSame(2, $monitor->incidents()->whereNull('resolved_at')->count());
        $this->assertNull($functional->fresh()->down_notified_at);
        Event::assertDispatchedTimes(IncidentCreated::class, 1);
        Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->cause === IncidentCause::STATUS_CODE);
    }

    public function test_failure_threshold_notifies_availability_incident_instead_of_newer_functional_incident(): void
    {
        $monitor = $this->monitorWithFailures(2);
        $availability = MonitorIncident::factory()->for($monitor)->create(['started_at' => now()->subMinutes(10)]);
        $functional = MonitorIncident::factory()->for($monitor)->create([
            'cause' => IncidentCause::FUNCTIONAL,
            'started_at' => now()->subMinute(),
        ]);

        app(CheckService::class)->check($monitor);

        Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->id === $availability->id);
        $this->assertNull($functional->fresh()->down_notified_at);
    }

    #[DataProvider('nonAvailabilityCauses')]
    public function test_uptime_recovery_does_not_resolve_functional_cause_without_check_id(IncidentCause $cause): void
    {
        $monitor = $this->monitorWithFailures(1);
        $functional = MonitorIncident::factory()->for($monitor)->create(['cause' => $cause]);
        $this->statusCode = 200;

        app(CheckService::class)->check($monitor);

        $this->assertNull($functional->fresh()->resolved_at);
        Event::assertNotDispatched(IncidentResolved::class);
    }

    #[DataProvider('nonAvailabilityCauses')]
    public function test_deferred_reemission_ignores_non_availability_incident_without_check_id(IncidentCause $cause): void
    {
        $monitor = $this->monitorWithFailures(3);
        $functional = MonitorIncident::factory()->for($monitor)->create([
            'cause' => $cause,
            'functional_check_id' => null,
        ]);

        app(CheckService::class)->reemitDeferredDownAlert($monitor);

        Queue::assertNotPushed(SendEmailNotification::class);
        $this->assertNull($functional->fresh()->down_notified_at);
    }

    #[DataProvider('nonAvailabilityCauses')]
    public function test_deferred_reemission_selects_availability_incident_before_newer_non_availability_incident(IncidentCause $cause): void
    {
        $monitor = $this->monitorWithFailures(3);
        $availability = MonitorIncident::factory()->for($monitor)->create(['started_at' => now()->subMinutes(10)]);
        $functional = MonitorIncident::factory()->for($monitor)->create([
            'cause' => $cause,
            'functional_check_id' => null,
            'started_at' => now()->subMinute(),
        ]);

        app(CheckService::class)->reemitDeferredDownAlert($monitor);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->id === $availability->id && $job->event === 'down');
        $this->assertNull($functional->fresh()->down_notified_at);
        $this->assertNotNull($availability->fresh()->down_notified_at);
    }

    public static function nonAvailabilityCauses(): array
    {
        return [
            'functional' => [IncidentCause::FUNCTIONAL],
            'business regression' => [IncidentCause::BUSINESS_REGRESSION],
            'smoke test' => [IncidentCause::FAILED_SMOKE_TEST],
        ];
    }

    private function monitorWithFailures(int $failures): Monitor
    {
        $monitor = Monitor::factory()->create([
            'url' => 'https://example.com/'.fake()->uuid(),
            'expected_status_code' => 200,
            'alert_after_failures' => 3,
        ]);
        $channel = NotificationChannel::factory()->create(['team_id' => $monitor->team_id, 'is_active' => true]);
        $monitor->notificationChannels()->attach($channel);

        for ($i = $failures; $i > 0; $i--) {
            MonitorCheck::factory()->for($monitor)->down()->create(['checked_at' => now()->subMinutes($i)]);
        }

        return $monitor;
    }
}
