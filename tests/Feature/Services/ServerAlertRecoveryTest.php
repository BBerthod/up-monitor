<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Services\ServerHealthDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServerAlertRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Queue::fake();
    }

    private function alert(Server $server, string $metric, array $attributes = []): Insight
    {
        return Insight::factory()->create(array_merge([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'payload' => ['server_id' => $server->id, 'metric' => $metric, 'value' => 100],
            'detected_at' => now()->subDays(4)->subHours(3),
            'notified_at' => now()->subHour(),
            'acknowledged_at' => null,
        ], $attributes));
    }

    private function healthyMetric(Server $server): ServerMetric
    {
        return ServerMetric::factory()->create([
            'server_id' => $server->id,
            'cpu_percent' => 10,
            'ram_percent' => 10,
            'disk_percent' => 10,
            'load_avg_5' => 0.5,
            'captured_at' => now(),
        ]);
    }

    public static function metrics(): array
    {
        return [
            ['cpu', 'CPU'], ['ram', 'RAM'], ['disk', 'disk'],
            ['load', 'load'], ['heartbeat', 'heartbeat'],
        ];
    }

    #[DataProvider('metrics')]
    public function test_recovery_is_queued_once_per_channel_for_previously_notified_alert(string $metricName, string $label): void
    {
        $server = Server::factory()->create(['name' => 'example', 'settings' => ['thresholds' => ['load_cores' => 4]]]);
        $email = NotificationChannel::factory()->create(['team_id' => $server->team_id, 'type' => 'email', 'is_active' => true]);
        $telegram = NotificationChannel::factory()->create(['team_id' => $server->team_id, 'type' => 'telegram', 'is_active' => true]);
        NotificationChannel::factory()->create(['team_id' => $server->team_id, 'is_active' => false]);
        NotificationChannel::factory()->slack()->create(['is_active' => true]);
        $alert = $this->alert($server, $metricName);
        $metric = $this->healthyMetric($server);
        $detector = app(ServerHealthDetector::class);

        $detector->evaluate($server, $metric);
        $detector->evaluate($server, $metric);

        Queue::assertPushed(SendInsightAlert::class, 2);
        foreach ([$email, $telegram] as $channel) {
            Queue::assertPushed(SendInsightAlert::class, fn ($job) => $job->insight->id === $alert->id
                && $job->channel->id === $channel->id
                && $job->afterCommit === true
                && $job->kind === 'recovery'
                && $job->titleOverride === "Server example: {$label} back to normal (alert open for 4 j 3 h)"
            );
        }
        $this->assertNotNull($alert->fresh()->acknowledged_at);
        $this->assertTrue($alert->fresh()->notified_at->equalTo($alert->notified_at));
    }

    public function test_unnotified_alert_resolves_without_recovery_notice(): void
    {
        $server = Server::factory()->create();
        NotificationChannel::factory()->slack()->create(['team_id' => $server->team_id, 'is_active' => true]);
        $alert = $this->alert($server, 'cpu', ['notified_at' => null]);

        app(ServerHealthDetector::class)->evaluate($server, $this->healthyMetric($server));

        $this->assertNotNull($alert->fresh()->acknowledged_at);
        Queue::assertNotPushed(SendInsightAlert::class);
    }

    public function test_manually_acknowledged_alert_does_not_generate_a_recovery(): void
    {
        $server = Server::factory()->create();
        NotificationChannel::factory()->slack()->create(['team_id' => $server->team_id, 'is_active' => true]);
        $this->alert($server, 'cpu', ['acknowledged_at' => now()->subHour()]);

        app(ServerHealthDetector::class)->evaluate($server, $this->healthyMetric($server));

        Queue::assertNotPushed(SendInsightAlert::class);
    }

    public function test_only_recovered_metric_and_server_generate_a_notice(): void
    {
        $server = Server::factory()->create();
        $otherServer = Server::factory()->create(['team_id' => $server->team_id]);
        NotificationChannel::factory()->slack()->create(['team_id' => $server->team_id, 'is_active' => true]);
        $recovered = $this->alert($server, 'cpu', ['severity' => InsightSeverity::WARNING]);
        $disk = $this->alert($server, 'disk');
        $other = $this->alert($otherServer, 'cpu');
        $metric = $this->healthyMetric($server);
        $metric->update(['disk_percent' => 99]);

        app(ServerHealthDetector::class)->evaluate($server, $metric);

        Queue::assertPushed(SendInsightAlert::class, 1);
        Queue::assertPushed(SendInsightAlert::class, fn ($job) => $job->insight->id === $recovered->id);
        $this->assertNull($disk->fresh()->acknowledged_at);
        $this->assertNull($other->fresh()->acknowledged_at);
    }
}
