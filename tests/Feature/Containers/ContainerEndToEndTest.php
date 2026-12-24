<?php

namespace Tests\Feature\Containers;

use App\Enums\ContainerEventType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Events\ContainersSnapshotReceived;
use App\Models\ContainerEvent;
use App\Models\Insight;
use App\Models\Server;
use App\Services\Containers\ContainerHealthDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ContainerEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixture_snapshot_creates_services_events_and_insight(): void
    {
        Cache::flush();
        Event::fake([ContainersSnapshotReceived::class]);
        $snapshot = $this->snapshot('snapshot.json');
        $this->travelTo(Carbon::parse($snapshot['captured_at']));
        $token = Server::generateIngestToken();
        $server = Server::factory()->withoutMonitoring()->create([
            'name' => 'app-example', 'is_active' => true, 'ingest_token_hash' => Server::hashIngestToken($token),
        ]);
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->postJson(route('api.servers.containers'), $snapshot, $headers)
            ->assertCreated()->assertJsonPath('services', 7);
        $container = $server->containers()->where('key', 'swarm:app-example')->sole();
        $plainOom = Insight::withoutGlobalScopes()->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('payload->container_key', $container->key)->where('payload->rule', 'oom')->sole();
        $this->assertSame(InsightSeverity::WARNING, $plainOom->severity);

        $this->travel(61)->seconds();
        Event::fake([ContainersSnapshotReceived::class]);
        $this->postJson(route('api.servers.containers'), $this->snapshot('snapshot-after-oom.json'), $headers)
            ->assertCreated()->assertJsonPath('services', 7);

        $this->assertSame(7, $server->containers()->active()->count());
        $this->assertGreaterThanOrEqual(2, ContainerEvent::where('type', ContainerEventType::OOM->value)
            ->where('server_container_id', $container->id)->count());
        $repeated = Insight::withoutGlobalScopes()->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('server_id', $server->id)->where('payload->container_key', $container->key)
            ->where('payload->rule', 'oom_repeated')->whereNull('acknowledged_at')->sole();
        $this->assertSame(InsightSeverity::CRITICAL, $repeated->severity);
        $this->assertNotNull($plainOom->fresh()->acknowledged_at);
        // No stopped_failed warning yet: the failed cron has been seen stopped for one minute only.
        Event::assertDispatched(ContainersSnapshotReceived::class, fn (ContainersSnapshotReceived $event): bool => $event->server->is($server) && $event->counts === ['total' => 7, 'critical' => 1, 'warning' => 0]);

        // The next actual snapshot omits app-example: ingestion marks it removed,
        // even though it is no longer in the collection passed to the detector.
        $next = $this->snapshot('snapshot-after-oom.json');
        $next['captured_at'] = now()->addMinute()->toIso8601String();
        $next['services'] = array_values(array_filter($next['services'], fn (array $s): bool => $s['name'] !== 'app-example'));
        $next['containers'] = array_values(array_filter($next['containers'], fn (array $c): bool => $c['swarm_service'] !== 'app-example'));
        $next['tasks'] = array_values(array_filter($next['tasks'], fn (array $t): bool => $t['service'] !== 'app-example'));
        $this->travel(61)->seconds();
        $this->postJson(route('api.servers.containers'), $next, $headers)->assertCreated();
        $this->assertNotNull($container->fresh()->removed_at);
        $this->assertNotNull($repeated->fresh()->acknowledged_at);
        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect()));
    }

    public function test_swarm_task_history_without_timestamps_does_not_create_crash_loop(): void
    {
        $this->assertSwarmTaskHistoryDoesNotCreateCrashLoop(false);
    }

    public function test_swarm_task_history_with_old_timestamps_does_not_create_crash_loop(): void
    {
        $this->assertSwarmTaskHistoryDoesNotCreateCrashLoop(true);
    }

    public function test_invalid_task_timestamp_is_rejected(): void
    {
        Cache::flush();
        $snapshot = $this->snapshot('snapshot.json');
        $this->travelTo(Carbon::parse($snapshot['captured_at']));
        $token = Server::generateIngestToken();
        Server::factory()->withoutMonitoring()->create([
            'name' => 'app-example', 'is_active' => true, 'ingest_token_hash' => Server::hashIngestToken($token),
        ]);
        $snapshot['tasks'][0]['timestamp'] = 'invalid-example-timestamp';

        $this->postJson(route('api.servers.containers'), $snapshot, ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.timestamp');
    }

    private function assertSwarmTaskHistoryDoesNotCreateCrashLoop(bool $withTimestamps): void
    {
        Cache::flush();
        Event::fake([ContainersSnapshotReceived::class]);
        $snapshot = $this->snapshot('snapshot.json');
        $this->travelTo(Carbon::parse($snapshot['captured_at']));
        $snapshot['containers'] = [$snapshot['containers'][0]];
        $snapshot['services'] = [$snapshot['services'][0]];
        $snapshot['tasks'] = [$snapshot['tasks'][0]];
        $timestamp = now()->subDays(14)->toIso8601String();

        for ($i = 0; $i < 5; $i++) {
            $task = [
                'id' => 'task-example-history-'.$i, 'service' => 'app-example',
                'desired_state' => 'shutdown', 'state' => 'failed', 'error' => 'Example failure',
            ];
            if ($withTimestamps) {
                $task['timestamp'] = $timestamp;
            }
            $snapshot['tasks'][] = $task;
        }

        $token = Server::generateIngestToken();
        $server = Server::factory()->withoutMonitoring()->create([
            'name' => 'app-example', 'is_active' => true, 'ingest_token_hash' => Server::hashIngestToken($token),
        ]);
        $headers = ['Authorization' => 'Bearer '.$token];

        for ($i = 0; $i < 2; $i++) {
            if ($i > 0) {
                $this->travel(60)->seconds();
                $snapshot['captured_at'] = now()->toIso8601String();
            }

            $this->postJson(route('api.servers.containers'), $snapshot, $headers)
                ->assertCreated()->assertJsonPath('services', 1);

            $container = $server->containers()->where('key', 'swarm:app-example')->sole();
            $this->assertSame('running', $container->state);
            $this->assertSame('healthy', $container->health);
            $this->assertSame(1, $container->replicas_running);
            $this->assertSame(1, $container->replicas_desired);
            $this->assertFalse(Insight::withoutGlobalScopes()->where('type', InsightType::CONTAINER_HEALTH->value)
                ->where('server_id', $server->id)->where('payload->container_key', $container->key)
                ->where('payload->rule', 'crash_loop')->whereNull('acknowledged_at')->exists());
            $this->assertSame(0, $container->events()->where('type', ContainerEventType::CRASH->value)
                ->whereBetween('occurred_at', [now()->subHour(), now()])->count());
            $this->assertSame($withTimestamps ? 5 : 0, $container->events()->where('type', ContainerEventType::CRASH->value)->count());
            if ($withTimestamps) {
                $this->assertSame(5, $container->events()->where('type', ContainerEventType::CRASH->value)
                    ->where('occurred_at', Carbon::parse($timestamp))->count());
            }
        }
    }

    private function snapshot(string $file): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/containers/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }
}
