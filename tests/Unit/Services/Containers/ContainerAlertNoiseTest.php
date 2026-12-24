<?php

namespace Tests\Unit\Services\Containers;

use App\Enums\ContainerEventType;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\ContainerEvent;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Services\Containers\ContainerHealthDetector;
use App\Services\Containers\ContainerSnapshotIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Sequences observed in production that alerted for nothing, or twice. */
class ContainerAlertNoiseTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    private string $stoppedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        $this->stoppedAt = now()->toIso8601String();
        Queue::fake();
        $this->server = Server::factory()->withoutMonitoring()->create(['name' => 'app-example']);
        NotificationChannel::factory()->telegram()->create(['team_id' => $this->server->team_id]);
    }

    public function test_compose_recreation_seen_on_two_snapshots_raises_nothing(): void
    {
        $this->snapshot('exited', 1);
        $this->travel(1)->minutes();
        $this->snapshot('exited', 1);
        $this->travel(1)->minutes();
        $this->snapshot('running', 0);

        $this->assertDatabaseCount('insights', 0);
        $this->assertNull($this->cron()->down_since);
    }

    public function test_compose_container_stopped_for_five_minutes_alerts_once(): void
    {
        for ($minute = 0; $minute <= 5; $minute++) {
            $this->snapshot('exited', 1);
            $this->travel(1)->minutes();
        }

        $this->assertNotNull($this->alert($this->cron(), 'stopped_failed'));
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_container_stopped_before_down_since_was_recorded_still_alerts(): void
    {
        $this->snapshot('exited', 1);
        $this->cron()->update(['down_since' => null]);

        for ($i = 0; $i < 3; $i++) {
            $this->travel(1)->minutes();
            $this->snapshot('exited', 1);
        }

        $this->assertNotNull($this->alert($this->cron(), 'stopped_failed'));
    }

    public function test_exit_code_zero_starts_no_clock(): void
    {
        $this->snapshot('exited', 0);

        $this->assertNull($this->cron()->down_since);
    }

    public function test_failed_deployment_leaving_the_service_down_is_one_alert(): void
    {
        $c = $this->swarm(running: 0);
        $this->rollback($c);
        $this->evaluate($c);
        $this->assertDatabaseCount('insights', 0);
        $this->assertSame('triggered', $this->ruleStatus($c, 'rollback'));

        $this->travel(2)->minutes();
        $this->evaluate($c);
        $this->assertNotNull($this->alert($c, 'service_down'));
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_rollback_alerts_when_the_service_returns_before_service_down(): void
    {
        $c = $this->swarm(running: 0);
        $this->rollback($c);
        $this->evaluate($c);
        $this->travel(1)->minutes();
        $c->update(['replicas_running' => 1, 'down_since' => null]);
        $this->evaluate($c);

        $this->assertNotNull($this->alert($c, 'rollback'));
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_rollback_during_an_open_outage_is_not_reported_even_after_it_ends(): void
    {
        $c = $this->swarm(running: 0);
        $c->update(['down_since' => now()->subDays(3)]);
        $this->evaluate($c);
        $this->travel(1)->minutes();
        $this->rollback($c);
        $this->evaluate($c);
        $this->assertDatabaseCount('insights', 1);

        $this->travel(1)->minutes();
        $c->update(['replicas_running' => 1, 'down_since' => null]);
        $this->evaluate($c);
        $this->evaluate($c);

        $this->assertDatabaseCount('insights', 1);
        $this->assertNull($this->alert($c, 'rollback'));
        $this->assertSame('triggered', $this->ruleStatus($c, 'rollback'));
    }

    public function test_a_later_rollback_is_reported_after_an_outage_ended(): void
    {
        $c = $this->swarm(running: 0);
        $c->update(['down_since' => now()->subMinutes(5)]);
        $this->evaluate($c);
        $c->update(['replicas_running' => 1, 'down_since' => null]);
        $this->evaluate($c);

        $this->travel(1)->minutes();
        $this->rollback($c);
        $this->evaluate($c);

        $this->assertNotNull($this->alert($c, 'rollback'));
    }

    public function test_service_down_supersedes_an_open_rollback_without_recovery_message(): void
    {
        $c = $this->swarm(running: 1);
        $this->rollback($c);
        $this->evaluate($c);
        $rollback = $this->alert($c, 'rollback');
        $rollback->update(['notified_at' => now()]);

        $this->travel(1)->minutes();
        $c->update(['replicas_running' => 0, 'down_since' => now()]);
        $this->evaluate($c);
        $this->assertNull($rollback->fresh()->acknowledged_at, 'Kept until service_down actually alerts.');

        $this->travel(2)->minutes();
        $this->evaluate($c);
        $down = $this->alert($c, 'service_down');
        $this->assertSame('critical', $down->severity->value);
        $this->assertNull($down->notified_at);
        $this->assertNotNull($rollback->fresh()->acknowledged_at);
        $this->assertSame('triggered', $this->ruleStatus($c, 'rollback'));
        Queue::assertNotPushed(SendInsightAlert::class);

        $c->update(['replicas_running' => 1, 'down_since' => null]);
        $this->evaluate($c);
        $this->evaluate($c);
        $this->assertNull($this->alert($c, 'rollback'));
    }

    public function test_unhealthy_restart_during_an_open_outage_opens_no_second_alert(): void
    {
        $c = $this->swarm(running: 0);
        $c->update(['down_since' => now()->subDays(2)]);
        $this->evaluate($c);

        $c->update(['state' => 'running', 'health' => 'unhealthy', 'unhealthy_streak' => 2]);
        $this->evaluate($c);
        $this->assertNull($this->alert($c, 'unhealthy'));
        $this->assertSame('triggered', $this->ruleStatus($c, 'unhealthy'));

        $c->update(['replicas_running' => 1, 'down_since' => null]);
        $this->evaluate($c);
        $this->assertNotNull($this->alert($c, 'unhealthy'));
        $this->assertNull($this->alert($c, 'service_down'));
    }

    private function snapshot(string $state, int $exitCode): void
    {
        $container = fn (string $service, string $state, int $exit): array => [
            'id' => 'id-example-'.$service, 'name' => $service, 'image' => 'example/app:1',
            'compose_project' => 'app-example', 'compose_service' => $service,
            'state' => $state, 'health' => 'none', 'exit_code' => $exit, 'restart_count' => 0,
            // One stop keeps one finished_at: otherwise each snapshot counts as a new crash.
            'finished_at' => $state === 'exited' ? $this->stoppedAt : null,
            'cpu_percent' => 0, 'mem_used_mb' => 10, 'mem_limit_mb' => 100,
        ];
        $result = app(ContainerSnapshotIngestor::class)->ingest($this->server, [
            'captured_at' => now()->toIso8601String(),
            'host' => ['nproc' => 4, 'mem_total_mb' => 8000],
            'services' => [], 'tasks' => [],
            'containers' => [$container('web', 'running', 0), $container('cron', $state, $exitCode)],
        ]);
        app(ContainerHealthDetector::class)->evaluate($this->server, $result->containers);
    }

    private function cron(): ServerContainer
    {
        return $this->server->containers()->where('key', 'compose:app-example/cron')->sole();
    }

    private function swarm(int $running): ServerContainer
    {
        return ServerContainer::factory()->swarm()->for($this->server)->create([
            'name' => 'app-example', 'replicas_desired' => 1, 'replicas_running' => $running,
            'down_since' => $running === 0 ? now() : null,
        ]);
    }

    private function rollback(ServerContainer $c): void
    {
        $c->update(['update_state' => 'rollback_completed']);
        ContainerEvent::factory()->for($c, 'serverContainer')
            ->create(['type' => ContainerEventType::ROLLBACK, 'occurred_at' => now()]);
    }

    private function evaluate(ServerContainer $c): void
    {
        app(ContainerHealthDetector::class)->evaluate($this->server, collect([$c->fresh()]));
    }

    private function ruleStatus(ServerContainer $c, string $rule): string
    {
        return collect(app(ContainerHealthDetector::class)->ruleStates($c->fresh()))->keyBy('rule')[$rule]['status'];
    }

    private function alert(ServerContainer $c, string $rule): ?Insight
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('payload->container_key', $c->key)->where('payload->rule', $rule)
            ->whereNull('acknowledged_at')->first();
    }
}
