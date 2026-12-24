<?php

namespace Tests\Feature\Services;

use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendEmailNotification;
use App\Jobs\ReemitServerCorrelatedDownAlert;
use App\Models\FunctionalCheck;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Services\MonitorFlapDampener;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ServerCorrelationAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        Cache::flush();
        Queue::fake();
        config([
            'monitoring.server_correlation_window_seconds' => 120,
            'monitoring.server_heartbeat_correlation_max_age_seconds' => 60,
            'monitoring.server_correlation_storm_threshold' => 3,
        ]);
    }

    #[DataProvider('serverInsights')]
    public function test_only_recent_unacknowledged_heartbeat_suppresses_down(string $metric, int $ageSeconds, bool $acknowledged, bool $suppressed): void
    {
        [$monitor, $incident, $server] = $this->serverMonitor();

        Insight::factory()->create([
            'team_id' => $monitor->team_id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'detected_at' => now()->subSeconds($ageSeconds),
            'acknowledged_at' => $acknowledged ? now() : null,
            'payload' => ['server_id' => $server->id, 'metric' => $metric],
        ]);

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertPushed(SendEmailNotification::class, $suppressed ? 0 : 1);
        $this->assertSame($suppressed, $incident->fresh()->down_notified_at === null);
    }

    public static function serverInsights(): array
    {
        return [
            'recent heartbeat' => ['heartbeat', 30, false, true],
            'expired heartbeat' => ['heartbeat', 61, false, false],
            'heartbeat at expiry' => ['heartbeat', 60, false, false],
            'acknowledged heartbeat' => ['heartbeat', 30, true, false],
            'cpu threshold' => ['cpu', 0, false, false],
            'ram threshold' => ['ram', 0, false, false],
            'disk threshold' => ['disk', 0, false, false],
        ];
    }

    #[DataProvider('deferredCauses')]
    public function test_second_server_outage_is_delivered_after_window_even_with_new_server_alerts(IncidentCause $cause): void
    {
        config(['monitoring.server_correlation_window_seconds' => 120]);
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        [$secondMonitor, $secondIncident] = $this->serverMonitor($server);
        $secondIncident->update(['cause' => $cause]);
        $service = app(NotificationService::class);

        $service->notifyDown($firstMonitor, $firstIncident);
        $service->notifyDown($secondMonitor, $secondIncident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, function ($job) use ($secondIncident) {
            return $job->incidentId === $secondIncident->id && $job->delay === 120;
        });
        $this->assertNull($secondIncident->fresh()->down_notified_at);

        $this->travel(121)->seconds();
        Cache::put("server_down_corr:{$server->id}", 1, now()->addSeconds(120));

        $job = collect(Queue::pushed(ReemitServerCorrelatedDownAlert::class))->sole();
        $job->handle($service);
        $job->handle($service);

        Queue::assertPushed(SendEmailNotification::class, 2);
        Queue::assertPushed(SendEmailNotification::class, function ($job) use ($secondIncident) {
            return $job->incident->id === $secondIncident->id && $job->event === 'down';
        });
        $this->assertNotNull($secondIncident->fresh()->down_notified_at);
    }

    public static function deferredCauses(): array
    {
        return [
            'availability failure' => [IncidentCause::STATUS_CODE],
            'slow response' => [IncidentCause::TIMEOUT],
            'functional failure' => [IncidentCause::FUNCTIONAL],
        ];
    }

    #[DataProvider('unsentFirstAlerts')]
    public function test_unsent_first_alert_does_not_silence_other_monitors(string $reason): void
    {
        config(['monitoring.server_heartbeat_correlation_max_age_seconds' => 900]);
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        [$secondMonitor, $secondIncident] = $this->serverMonitor($server);
        [$thirdMonitor, $thirdIncident] = $this->serverMonitor($server);

        if ($reason === 'no channels') {
            $firstMonitor->notificationChannels()->detach();
        } elseif ($reason === 'inactive channel') {
            $firstMonitor->notificationChannels()->update(['is_active' => false]);
        } elseif ($reason === 'cooldown') {
            $channel = $firstMonitor->notificationChannels()->sole();
            Cache::put("notify:{$firstMonitor->id}:{$channel->id}:down", true, now()->addMinutes(5));
        } else {
            app(MonitorFlapDampener::class)->markMuted($firstMonitor, $firstIncident);
        }

        $service = app(NotificationService::class);
        $service->notifyDown($firstMonitor, $firstIncident);

        Queue::assertNotPushed(SendEmailNotification::class);
        $this->assertFalse(Cache::has("server_down_corr:{$server->id}"));
        $this->assertFalse(Cache::has("server_down_corr_sent:{$server->id}"));

        $service->notifyDown($secondMonitor, $secondIncident);
        $service->notifyDown($thirdMonitor, $thirdIncident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->id === $secondIncident->id && $job->event === 'down');
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, 1);

        $this->travel(121)->seconds();
        foreach (Queue::pushed(ReemitServerCorrelatedDownAlert::class) as $job) {
            $job->handle($service);
        }

        Queue::assertPushed(SendEmailNotification::class, 1);
        $this->assertNull($thirdIncident->fresh()->down_notified_at);
    }

    public static function unsentFirstAlerts(): array
    {
        return [
            'no channels' => ['no channels'],
            'inactive channel' => ['inactive channel'],
            'all channels in cooldown' => ['cooldown'],
            'flap mute' => ['flapping'],
        ];
    }

    #[DataProvider('sentMarkerLifetimes')]
    public function test_sent_marker_lasts_for_longer_correlation_period(int $heartbeatMaxAge, int $expectedLifetime): void
    {
        config(['monitoring.server_heartbeat_correlation_max_age_seconds' => $heartbeatMaxAge]);
        [$monitor, $incident, $server] = $this->serverMonitor();

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        $this->assertTrue(Cache::has("server_down_corr_sent:{$server->id}"));
        $this->travel($expectedLifetime - 1)->seconds();
        $this->assertTrue(Cache::has("server_down_corr_sent:{$server->id}"));
        $this->travel(1)->seconds();
        $this->assertFalse(Cache::has("server_down_corr_sent:{$server->id}"));
    }

    public static function sentMarkerLifetimes(): array
    {
        return ['correlation window is longer' => [60, 120], 'heartbeat max age is longer' => [900, 900]];
    }

    #[DataProvider('serverOutages')]
    public function test_deferred_server_alerts_only_deliver_below_storm_threshold(int $outageCount, int $threshold, bool $heartbeat, bool $suppressed): void
    {
        config([
            'monitoring.server_correlation_window_seconds' => 120,
            'monitoring.server_correlation_storm_threshold' => $threshold,
            'monitoring.server_heartbeat_correlation_max_age_seconds' => $heartbeat ? 60 : 900,
        ]);
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        $service = app(NotificationService::class);
        $service->notifyDown($firstMonitor, $firstIncident);

        if ($heartbeat) {
            Insight::factory()->create([
                'team_id' => $firstMonitor->team_id,
                'site' => 'example.com',
                'type' => InsightType::SERVER_HEALTH,
                'detected_at' => now(),
                'acknowledged_at' => null,
                'notified_at' => now(),
                'payload' => ['server_id' => $server->id, 'metric' => 'heartbeat'],
            ]);
        }

        $deferredIncidents = [];
        for ($i = 1; $i < $outageCount; $i++) {
            [$monitor, $incident] = $this->serverMonitor($server);
            $service->notifyDown($monitor, $incident);
            $deferredIncidents[] = $incident;
        }

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, $outageCount - 1);

        $this->travel(121)->seconds();
        foreach (Queue::pushed(ReemitServerCorrelatedDownAlert::class) as $job) {
            $job->handle($service);
        }

        Queue::assertPushed(SendEmailNotification::class, $suppressed ? 1 : $outageCount);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, $outageCount - 1);
        foreach ($deferredIncidents as $incident) {
            $this->assertSame($suppressed, $incident->fresh()->down_notified_at === null);
        }
    }

    public static function serverOutages(): array
    {
        return [
            'three sites, correlation window' => [3, 3, false, true],
            'fifteen sites, correlation window' => [15, 3, false, true],
            'three sites, heartbeat expiry' => [3, 3, true, true],
            'fifteen sites, heartbeat expiry' => [15, 3, true, true],
            'two sites, heartbeat expiry' => [2, 3, true, false],
            'configured lower threshold, correlation window' => [2, 2, false, true],
            'configured lower threshold, heartbeat expiry' => [2, 2, true, true],
            'configured higher threshold, correlation window' => [3, 4, false, false],
            'configured higher threshold, heartbeat expiry' => [3, 4, true, false],
        ];
    }

    #[DataProvider('excludedStormIncidents')]
    public function test_storm_count_excludes_unrelated_or_ineligible_incidents(string $excluded): void
    {
        config(['monitoring.server_heartbeat_correlation_max_age_seconds' => 900]);
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        [$secondMonitor, $secondIncident] = $this->serverMonitor($server);
        [$otherMonitor, $otherIncident] = $this->serverMonitor($server);

        match ($excluded) {
            'inactive' => $otherMonitor->update(['is_active' => false]),
            'resolved' => $otherIncident->update(['resolved_at' => now()]),
            'other server' => $otherMonitor->site->update([
                'server_id' => Server::factory()->for($server->team)->create()->id,
            ]),
            'functional check' => $otherIncident->update([
                'functional_check_id' => FunctionalCheck::factory()->for($otherMonitor)->create()->id,
            ]),
            default => $otherIncident->update(['cause' => IncidentCause::from($excluded)]),
        };
        $service = app(NotificationService::class);
        $service->notifyDown($firstMonitor, $firstIncident);
        $service->notifyDown($secondMonitor, $secondIncident);

        $this->travel(121)->seconds();
        (new ReemitServerCorrelatedDownAlert($secondIncident->id))->handle($service);

        Queue::assertPushed(SendEmailNotification::class, 2);
        $this->assertNotNull($secondIncident->fresh()->down_notified_at);
    }

    public static function excludedStormIncidents(): array
    {
        return [
            'inactive monitor' => ['inactive'],
            'resolved incident' => ['resolved'],
            'another server' => ['other server'],
            'linked functional check' => ['functional check'],
            'functional cause' => [IncidentCause::FUNCTIONAL->value],
            'business regression' => [IncidentCause::BUSINESS_REGRESSION->value],
            'smoke test' => [IncidentCause::FAILED_SMOKE_TEST->value],
            'latency incident' => [IncidentCause::TIMEOUT->value],
        ];
    }

    #[DataProvider('heartbeatNotifications')]
    public function test_heartbeat_storm_is_only_suppressed_when_heartbeat_was_notified(bool $notified): void
    {
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        [$secondMonitor, $secondIncident] = $this->serverMonitor($server);
        [$thirdMonitor, $thirdIncident] = $this->serverMonitor($server);
        Insight::factory()->create([
            'team_id' => $firstMonitor->team_id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'detected_at' => now()->subSeconds(30),
            'acknowledged_at' => null,
            'notified_at' => $notified ? now() : null,
            'payload' => ['server_id' => $server->id, 'metric' => 'heartbeat'],
        ]);
        $service = app(NotificationService::class);

        foreach ([[$firstMonitor, $firstIncident], [$secondMonitor, $secondIncident], [$thirdMonitor, $thirdIncident]] as [$monitor, $incident]) {
            $service->notifyDown($monitor, $incident);
        }

        Queue::assertNotPushed(SendEmailNotification::class);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, 3);

        $this->travel(31)->seconds();
        foreach (Queue::pushed(ReemitServerCorrelatedDownAlert::class) as $job) {
            $job->handle($service);
            $job->handle($service);
        }

        Queue::assertPushed(SendEmailNotification::class, $notified ? 0 : 1);
        if (! $notified) {
            Queue::assertPushed(SendEmailNotification::class, fn ($job) => $job->incident->id === $firstIncident->id && $job->event === 'down');
        }
        $this->assertSame($notified, $firstIncident->fresh()->down_notified_at === null);
        $this->assertNull($secondIncident->fresh()->down_notified_at);
        $this->assertNull($thirdIncident->fresh()->down_notified_at);
    }

    public static function heartbeatNotifications(): array
    {
        return ['unnotified heartbeat' => [false], 'notified heartbeat' => [true]];
    }

    public function test_correlation_window_is_extended_by_each_deferred_alert(): void
    {
        [$firstMonitor, $firstIncident, $server] = $this->serverMonitor();
        [$secondMonitor, $secondIncident] = $this->serverMonitor($server);
        [$thirdMonitor, $thirdIncident] = $this->serverMonitor($server);
        $service = app(NotificationService::class);
        $service->notifyDown($firstMonitor, $firstIncident);

        $this->travel(100)->seconds();
        $service->notifyDown($secondMonitor, $secondIncident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, 1);

        $this->travel(100)->seconds();
        $service->notifyDown($thirdMonitor, $thirdIncident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, 2);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, fn ($job) => $job->incidentId === $thirdIncident->id && $job->delay === 120);
        $this->assertNull($secondIncident->fresh()->down_notified_at);
        $this->assertNull($thirdIncident->fresh()->down_notified_at);
    }

    public function test_heartbeat_suppression_is_retried_when_insight_expires(): void
    {
        [$monitor, $incident, $server] = $this->serverMonitor();
        Insight::factory()->create([
            'team_id' => $monitor->team_id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'detected_at' => now()->subSeconds(30),
            'acknowledged_at' => null,
            'payload' => ['server_id' => $server->id, 'metric' => 'heartbeat'],
        ]);
        $service = app(NotificationService::class);

        $service->notifyDown($monitor, $incident);

        Queue::assertNotPushed(SendEmailNotification::class);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, function ($job) use ($incident) {
            return $job->incidentId === $incident->id && $job->delay->equalTo(now()->addSeconds(30));
        });

        $this->travel(31)->seconds();
        (new ReemitServerCorrelatedDownAlert($incident->id))->handle($service);

        Queue::assertPushed(SendEmailNotification::class, 1);
        $this->assertNotNull($incident->fresh()->down_notified_at);
    }

    public function test_heartbeat_deferral_uses_latest_detection(): void
    {
        [$monitor, $incident, $server] = $this->serverMonitor();
        foreach ([50, 10] as $ageSeconds) {
            Insight::factory()->create([
                'team_id' => $monitor->team_id,
                'site' => 'example.com',
                'type' => InsightType::SERVER_HEALTH,
                'detected_at' => now()->subSeconds($ageSeconds),
                'acknowledged_at' => null,
                'payload' => ['server_id' => $server->id, 'metric' => 'heartbeat'],
            ]);
        }

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertNotPushed(SendEmailNotification::class);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, 1);
        Queue::assertPushed(ReemitServerCorrelatedDownAlert::class, fn ($job) => $job->incidentId === $incident->id && $job->delay->equalTo(now()->addSeconds(50)));
        $this->assertNull($incident->fresh()->down_notified_at);
    }

    #[DataProvider('cancelledRetries')]
    public function test_deferred_server_alert_skips_resolved_or_inactive_monitor(bool $resolved): void
    {
        [$monitor, $incident] = $this->serverMonitor();
        if ($resolved) {
            $incident->resolve();
        } else {
            $monitor->update(['is_active' => false]);
        }

        (new ReemitServerCorrelatedDownAlert($incident->id))->handle(app(NotificationService::class));

        Queue::assertNothingPushed();
        $this->assertNull($incident->fresh()->down_notified_at);
    }

    public static function cancelledRetries(): array
    {
        return ['resolved' => [true], 'inactive' => [false]];
    }

    public function test_failed_job_logs_incident_and_error(): void
    {
        [, $incident] = $this->serverMonitor();
        Log::shouldReceive('error')->once()->with('ReemitServerCorrelatedDownAlert: failed', [
            'incident_id' => $incident->id,
            'error' => 'Fake queue failure',
        ]);

        (new ReemitServerCorrelatedDownAlert($incident->id))->failed(new RuntimeException('Fake queue failure'));
    }

    private function serverMonitor(?Server $server = null): array
    {
        $team = $server?->team ?? Team::factory()->create();
        $server ??= Server::factory()->for($team)->create();
        $site = Site::factory()->for($team)->create(['server_id' => $server->id]);
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/'.fake()->uuid(),
            'site_id' => $site->id,
        ]);
        $channel = NotificationChannel::factory()->for($team)->create(['is_active' => true]);
        $monitor->notificationChannels()->attach($channel);
        $incident = MonitorIncident::factory()->for($monitor)->create();

        return [$monitor, $incident, $server];
    }
}
