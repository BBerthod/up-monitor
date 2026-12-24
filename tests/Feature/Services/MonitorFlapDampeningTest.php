<?php

namespace Tests\Feature\Services;

use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\MonitorMethod;
use App\Jobs\Notifications\SendEmailNotification;
use App\Mail\MonitorAlertMail;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\CheckService;
use App\Support\UrlSafetyValidator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Notification flap dampening: mute down/up alerts after N incidents in a
 * window, send one "flapping" notice, then one "stable" notice after the
 * monitor stays up with no new incident for stable_minutes.
 *
 * Incidents and checks keep being written; only the jobs dispatched to
 * notification channels change.
 */
class MonitorFlapDampeningTest extends TestCase
{
    use RefreshDatabase;

    private CheckService $service;

    private int $siteStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'monitoring.notification_cooldown_minutes' => 0,
            'monitoring.flap_window_minutes' => 0,
            'monitoring.flapping.min_incidents' => 4,
            'monitoring.flapping.window_minutes' => 120,
            'monitoring.flapping.stable_minutes' => 30,
        ]);

        Cache::flush();
        $this->service = app(CheckService::class);
        Carbon::setTestNow(Carbon::parse('2026-10-26 10:00:00'));

        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A
            ? [['ip' => '93.184.216.34']]
            : []);

        Http::fake(fn () => Http::response($this->siteStatus === 200 ? 'OK' : 'Error', $this->siteStatus));
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    public function test_three_incidents_in_window_send_normal_down_and_up_alerts(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->cycleDownUp($monitor, 3);

        $this->assertSame(
            ['down', 'up', 'down', 'up', 'down', 'up'],
            $this->emailEvents(),
        );
        $this->assertDatabaseCount('monitor_incidents', 3);
    }

    public function test_fourth_incident_sends_one_flapping_notice_and_mutes_further_down_up(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->cycleDownUp($monitor, 3);
        $this->tickCheck($monitor, 500);

        $this->assertSame(
            ['down', 'up', 'down', 'up', 'down', 'up', 'flapping'],
            $this->emailEvents(),
        );
        $this->assertDatabaseCount('monitor_incidents', 4);

        // Recovery of the 4th incident, then a 5th down/up: muted.
        $this->tickCheck($monitor, 200);
        $this->tickCheck($monitor, 500);
        $this->tickCheck($monitor, 200);

        $this->assertSame(
            ['down', 'up', 'down', 'up', 'down', 'up', 'flapping'],
            $this->emailEvents(),
        );
        $this->assertDatabaseCount('monitor_incidents', 5);
        $this->assertTrue(Cache::has("monitor:{$monitor->id}:flapping"));
    }

    public function test_stable_up_check_with_no_state_change_sends_one_stable_notice(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        foreach ([100, 70, 40, 5] as $index => $minutesAgo) {
            MonitorIncident::factory()->for($monitor)->create([
                'started_at' => now()->subMinutes($minutesAgo),
                'resolved_at' => $index === 3 ? now() : now()->subMinutes($minutesAgo - 4),
                'down_notified_at' => now()->subMinutes($minutesAgo),
            ]);
        }

        $latest = $monitor->incidents()->latest('started_at')->first();
        Cache::put("monitor:{$monitor->id}:flapping", [
            'started_at' => $latest->started_at->toIso8601String(),
            'incident_id' => $latest->id,
        ], now()->addDay());

        MonitorCheck::factory()->for($monitor)->create([
            'status' => CheckStatus::UP,
            'status_code' => 200,
            'checked_at' => now()->subMinute(),
        ]);

        // Still inside the 30-minute stable window: UP→UP must not notify.
        Carbon::setTestNow(now()->addMinutes(10));
        $this->tickCheck($monitor, 200, advance: false);

        $this->assertSame([], $this->emailEvents());
        $this->assertTrue(Cache::has("monitor:{$monitor->id}:flapping"));

        // 30 minutes after the last incident resolved, an UP→UP check lifts the mute.
        Carbon::setTestNow(Carbon::parse('2026-10-26 10:00:00')->addMinutes(30));
        $this->tickCheck($monitor, 200, advance: false);

        $this->assertSame(['stable'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));

        $this->tickCheck($monitor, 200);
        $this->assertSame(['stable'], $this->emailEvents());
    }

    public function test_flap_dampening_disabled_when_min_incidents_is_zero(): void
    {
        config(['monitoring.flapping.min_incidents' => 0]);
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->cycleDownUp($monitor, 4);

        $this->assertSame(
            ['down', 'up', 'down', 'up', 'down', 'up', 'down', 'up'],
            $this->emailEvents(),
        );
        $this->assertDatabaseCount('monitor_incidents', 4);
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));
    }

    public function test_sustained_outage_releases_mute_and_sends_one_down_alert(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->seedMutedOpenIncident($monitor, openForMinutes: 45);

        $this->tickCheck($monitor, 500, advance: false);

        $this->assertSame(['down'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));

        $job = collect(Queue::pushed(SendEmailNotification::class))->first();
        $this->assertNotNull($job->check);
    }

    public function test_sustained_outage_sends_only_one_down_alert_across_successive_checks(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->seedMutedOpenIncident($monitor, openForMinutes: 45);

        $this->tickCheck($monitor, 500, advance: false);
        Carbon::setTestNow(now()->addMinute());
        $this->tickCheck($monitor, 500, advance: false);

        $this->assertSame(['down'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));
    }

    public function test_open_incident_shorter_than_stable_window_keeps_mute(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        $this->seedMutedOpenIncident($monitor, openForMinutes: 10);

        $this->tickCheck($monitor, 500, advance: false);

        $this->assertSame([], $this->emailEvents());
        $this->assertTrue(Cache::has("monitor:{$monitor->id}:flapping"));
    }

    public function test_down_mail_renders_when_check_payload_is_null(): void
    {
        $html = (new MonitorAlertMail('down', [
            'monitor' => ['id' => 1, 'name' => 'Example Admin', 'url' => 'https://example.com'],
            'incident' => ['cause' => 'status_code', 'started_at' => now()->toIso8601String()],
            'check' => null,
        ]))->render();

        $this->assertStringContainsString('is Down', $html);
        $this->assertStringContainsString('status_code', $html);
        $this->assertStringNotContainsString('Status Code:', $html);
        $this->assertStringNotContainsString('Response Time:', $html);
    }

    public function test_sustained_outage_swallowed_by_deploy_window_clears_down_notified_at(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();
        $this->seedMutedOpenIncident($monitor, openForMinutes: 45);

        $open = $monitor->incidents()->whereNull('resolved_at')->first();
        $this->assertNotNull($open->down_notified_at);

        $monitor->update(['deploying_until' => now()->addMinutes(10)]);

        $this->tickCheck($monitor, 500, advance: false);

        $this->assertSame([], $this->emailEvents());
        $this->assertNull($open->fresh()->down_notified_at);
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));

        $monitor->update(['deploying_until' => now()->subMinute()]);
        $this->service->reemitDeferredDownAlert($monitor->fresh());

        $this->assertSame(['down'], $this->emailEvents());
        $this->assertNotNull($open->fresh()->down_notified_at);
    }

    public function test_functional_incidents_do_not_trigger_mute(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        foreach ([100, 70, 40, 5] as $minutesAgo) {
            MonitorIncident::factory()->for($monitor)->create([
                'started_at' => now()->subMinutes($minutesAgo),
                'resolved_at' => now()->subMinutes($minutesAgo - 4),
                'cause' => IncidentCause::FUNCTIONAL,
                'down_notified_at' => now()->subMinutes($minutesAgo),
            ]);
        }

        $this->tickCheck($monitor, 500);

        $this->assertSame(['down'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));
        $this->assertDatabaseCount('monitor_incidents', 5);
    }

    public function test_incident_after_stable_does_not_immediately_remute(): void
    {
        Queue::fake();
        $monitor = $this->httpMonitor();

        foreach ([100, 70, 40, 5] as $index => $minutesAgo) {
            MonitorIncident::factory()->for($monitor)->create([
                'started_at' => now()->subMinutes($minutesAgo),
                'resolved_at' => $index === 3 ? now() : now()->subMinutes($minutesAgo - 4),
                'down_notified_at' => now()->subMinutes($minutesAgo),
            ]);
        }

        $latest = $monitor->incidents()->latest('started_at')->first();
        Cache::put("monitor:{$monitor->id}:flapping", [
            'started_at' => $latest->started_at->toIso8601String(),
            'incident_id' => $latest->id,
        ], now()->addDay());

        MonitorCheck::factory()->for($monitor)->create([
            'status' => CheckStatus::UP,
            'status_code' => 200,
            'checked_at' => now()->subMinute(),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-26 10:00:00')->addMinutes(30));
        $this->tickCheck($monitor, 200, advance: false);

        $this->assertSame(['stable'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));
        $this->assertTrue(Cache::has("monitor:{$monitor->id}:flap-stable-at"));

        $this->tickCheck($monitor, 500);

        $this->assertSame(['stable', 'down'], $this->emailEvents());
        $this->assertFalse(Cache::has("monitor:{$monitor->id}:flapping"));
    }

    /**
     * Four incidents in the flap window (so lifting mute would remute without
     * the release marker), latest still open, previous check already DOWN.
     */
    private function seedMutedOpenIncident(Monitor $monitor, int $openForMinutes): void
    {
        foreach ([100, 70, 50] as $minutesAgo) {
            MonitorIncident::factory()->for($monitor)->create([
                'started_at' => now()->subMinutes($minutesAgo),
                'resolved_at' => now()->subMinutes($minutesAgo - 4),
                'down_notified_at' => now()->subMinutes($minutesAgo),
            ]);
        }

        $open = MonitorIncident::factory()->for($monitor)->create([
            'started_at' => now()->subMinutes($openForMinutes),
            'resolved_at' => null,
            'down_notified_at' => now()->subMinutes($openForMinutes),
        ]);

        Cache::put("monitor:{$monitor->id}:flapping", [
            'started_at' => $open->started_at->toIso8601String(),
            'incident_id' => $open->id,
        ], now()->addDays(7));

        MonitorCheck::factory()->for($monitor)->down()->create([
            'checked_at' => now()->subMinute(),
        ]);
    }

    private function httpMonitor(): Monitor
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'name' => 'Example Admin',
            'url' => 'https://example.com',
            'method' => MonitorMethod::GET,
            'expected_status_code' => 200,
            'keyword' => null,
            'alert_after_failures' => 1,
        ]);
        $channel = NotificationChannel::factory()->for($team)->create(['is_active' => true]);
        $monitor->notificationChannels()->attach($channel);

        return $monitor;
    }

    private function cycleDownUp(Monitor $monitor, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->tickCheck($monitor, 500);
            $this->tickCheck($monitor, 200);
        }
    }

    private function tickCheck(Monitor $monitor, int $status, bool $advance = true): void
    {
        if ($advance) {
            Carbon::setTestNow(now()->addMinute());
        }

        $this->siteStatus = $status;
        $this->service->check($monitor->fresh());
    }

    /**
     * @return list<string>
     */
    private function emailEvents(): array
    {
        return collect(Queue::pushed(SendEmailNotification::class))
            ->map(fn (SendEmailNotification $job): string => $job->event)
            ->values()
            ->all();
    }
}
