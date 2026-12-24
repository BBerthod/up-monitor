<?php

namespace Tests\Feature\Jobs;

use App\Enums\ChannelType;
use App\Enums\IncidentCause;
use App\Enums\KpiSource;
use App\Enums\MonitorType;
use App\Jobs\DispatchKpiCollection;
use App\Jobs\Notifications\SendBusinessKpiDigestNotification;
use App\Jobs\Notifications\SendBusinessKpiNotification;
use App\Jobs\Notifications\SendWebhookNotification;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\HealthScoreService;
use App\Services\KpiCollector;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * The 03:00 KPI collection raises many TTFB alerts at once. Each webhook wakes
 * an agent on the other side, so a wave sends ONE grouped webhook listing them
 * all, while the other alerts keep their immediate, one-per-webhook delivery.
 */
class TtfbWebhookDigestTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private NotificationChannel $webhook;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->team = Team::factory()->create();
        $this->webhook = NotificationChannel::factory()->for($this->team)->webhook()->create(['is_active' => true]);
        NotificationChannel::factory()->for($this->team)->slack()->create(['is_active' => true]);
    }

    /**
     * Orphan HTTP monitors (fallback path of the collection), one per host.
     * A regressing host has a 100 ms history and a 400 ms collection twelve
     * hours ago, so the 400 ms collection of the wave confirms a major
     * regression; a steady host stays at 100 ms.
     *
     * @param  list<string>  $regressing
     * @param  list<string>  $steady
     */
    private function runWave(array $regressing, array $steady = []): void
    {
        foreach ([...$regressing, ...$steady] as $host) {
            Monitor::factory()->for($this->team)->create([
                'type' => MonitorType::HTTP,
                'url' => "https://{$host}",
                'is_active' => true,
                'site_id' => null,
            ]);

            for ($day = 8; $day >= 1; $day--) {
                $this->snapshot($host, 100.0, now()->subDays($day)->subHours(13));
            }

            $this->snapshot($host, in_array($host, $regressing, true) ? 400.0 : 100.0, now()->subHours(12));
        }

        $collector = Mockery::mock(KpiCollector::class);
        $collector->shouldReceive('siteNameFromUrl')->andReturnUsing(fn (string $url) => parse_url($url, PHP_URL_HOST));
        $collector->shouldReceive('collectForMonitor')->andReturnUsing(
            fn (Monitor $monitor): array => [$this->snapshot(
                $host = parse_url($monitor->url, PHP_URL_HOST),
                in_array($host, $regressing, true) ? 400.0 : 100.0,
                now(),
            )],
        );

        (new DispatchKpiCollection)->handle(
            $collector,
            app(KpiRegressionDetector::class),
            app(HealthScoreService::class),
        );
    }

    private function snapshot(string $host, float $value, $capturedAt): KpiSnapshot
    {
        return KpiSnapshot::create([
            'site' => $host,
            'source' => KpiSource::TTFB->value,
            'metric' => 'ttfb_p50_ms',
            'value' => $value,
            'period_days' => 1,
            'captured_at' => $capturedAt,
        ]);
    }

    public function test_a_wave_of_ttfb_alerts_sends_one_webhook_listing_them_all(): void
    {
        $hosts = ['a.example.com', 'b.example.com', 'c.example.com'];

        $this->runWave($hosts, steady: ['d.example.com']);

        $this->assertSame(3, BusinessKpiIncident::count());

        Queue::assertPushed(SendBusinessKpiDigestNotification::class, 1);
        Queue::assertPushed(SendBusinessKpiDigestNotification::class, function (SendBusinessKpiDigestNotification $job) use ($hosts): bool {
            $payload = $job->payload;

            return $job->channel->is($this->webhook)
                && $payload['event'] === 'business_kpi.regression'
                && $payload['count'] === 3
                && count($payload['alerts']) === 3
                && collect($payload['alerts'])->pluck('site')->sort()->values()->all() === $hosts
                && collect($payload['alerts'])->every(fn (array $alert): bool => $alert['severity'] === 'major'
                    && (float) $alert['current_value'] === 400.0
                    && $alert['threshold_value'] === 250.0)
                && in_array($payload['incident']['site'], $hosts, true);
        });

        // No per-alert webhook any more; the other channels keep one per alert.
        Queue::assertPushed(SendBusinessKpiNotification::class, 3);
        Queue::assertNotPushed(
            SendBusinessKpiNotification::class,
            fn (SendBusinessKpiNotification $job): bool => $job->channel->type === ChannelType::WEBHOOK,
        );

        $this->assertSame(0, BusinessKpiIncident::whereNull('notification_sent_at')->count());
    }

    public function test_a_wave_without_alert_sends_nothing(): void
    {
        $this->runWave([], steady: ['a.example.com', 'b.example.com']);

        $this->assertSame(0, BusinessKpiIncident::count());
        Queue::assertNotPushed(SendBusinessKpiDigestNotification::class);
        Queue::assertNotPushed(SendBusinessKpiNotification::class);
    }

    public function test_a_down_alert_still_leaves_immediately_one_per_webhook(): void
    {
        $monitor = Monitor::factory()->for($this->team)->create(['type' => MonitorType::HTTP, 'site_id' => null]);
        $monitor->notificationChannels()->attach($this->webhook);
        $incident = MonitorIncident::create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => now(),
        ]);

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertPushed(SendWebhookNotification::class, 1);
        Queue::assertNotPushed(SendBusinessKpiDigestNotification::class);
    }

    public function test_a_major_regression_of_another_source_reaches_webhooks_at_once(): void
    {
        $detector = app(KpiRegressionDetector::class);
        $incident = BusinessKpiIncident::create([
            'site' => 'a.example.com',
            'team_id' => $this->team->id,
            'source' => KpiSource::GSC->value,
            'metric' => 'clicks_28d',
            'severity' => 'major',
            'baseline_value' => 1000,
            'current_value' => 500,
            'delta_pct' => -50,
            'detected_at' => now(),
        ]);

        (new \ReflectionMethod($detector, 'sendIncidentNotification'))->invoke($detector, $incident, $this->team->id);

        Queue::assertPushed(
            SendBusinessKpiNotification::class,
            fn (SendBusinessKpiNotification $job): bool => $job->channel->is($this->webhook),
        );

        $detector->flushTtfbWebhookDigest();
        Queue::assertNotPushed(SendBusinessKpiDigestNotification::class);
    }

    public function test_the_digest_job_posts_the_payload_to_the_channel_url(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->webhook->update(['settings' => ['url' => 'https://hooks.example.com/up']]);

        $payload = ['event' => 'business_kpi.regression', 'message' => 'm', 'incident' => ['id' => 1], 'grouped' => true, 'count' => 1, 'alerts' => [['id' => 1]]];

        (new SendBusinessKpiDigestNotification($this->webhook->fresh(), $payload))->handle();

        Http::assertSent(fn ($request): bool => $request->url() === 'https://hooks.example.com/up'
            && $request->data() === $payload);
    }
}
