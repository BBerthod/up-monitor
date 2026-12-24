<?php

namespace Tests\Unit\Services\Containers;

use App\Enums\ContainerEventType;
use App\Models\ContainerEvent;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Services\Containers\ContainerEventDeriver;
use App\Services\Containers\ContainerSnapshotIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ContainerEventDeriverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_oom_killed_container_yields_oom_event(): void
    {
        $current = $this->swarm();
        $events = $this->derive($current, $current->attributesToArray(), $this->group());
        $oom = collect($events)->firstWhere('type', ContainerEventType::OOM);

        $this->assertNotNull($oom);
        $this->assertInstanceOf(Carbon::class, $oom['occurred_at']);
        $this->assertSame('2026-11-09T15:59:50+00:00', $oom['occurred_at']->toIso8601String());
        $this->assertSame(137, $oom['exit_code']);
        $this->assertSame('a00000000006:2026-11-09T15:59:50+00:00', $oom['source_ref']);
    }

    public function test_exit_137_without_oom_flag_is_not_oom(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        foreach ($group['containers'] as &$container) {
            $container['oom_killed'] = false;
        }
        unset($container);

        $this->assertNotContains(ContainerEventType::OOM, array_column($this->derive($current, $current->attributesToArray(), $group), 'type'));
    }

    public function test_failed_swarm_task_yields_crash(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['tasks'][2]['error'] = str_repeat('é', 300);
        $group['tasks'][2]['timestamp'] = '2026-10-26T16:00:00Z';
        $events = $this->derive($current, $current->attributesToArray(), $group);
        $crash = collect($events)->firstWhere('type', ContainerEventType::CRASH);

        $this->assertNotNull($crash);
        $this->assertSame('task-example-oom-one', $crash['source_ref']);
        $this->assertSame('2026-11-09T15:59:50+00:00', $crash['occurred_at']->toIso8601String());
        $this->assertSame(255, mb_strlen($crash['message']));
    }

    public function test_later_snapshot_skips_failed_task_without_container_or_timestamp(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [];
        $group['tasks'] = [$group['tasks'][2]];
        $events = $this->derive($current, $current->attributesToArray(), $group);

        $this->assertNotContains(ContainerEventType::CRASH, array_column($events, 'type'));
    }

    public function test_old_task_timestamp_yields_crash_on_first_and_later_snapshots(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [];
        $group['tasks'] = [$group['tasks'][2]];
        $timestamp = Carbon::parse($group['captured_at'])->subDays(14)->toIso8601String();
        $group['tasks'][0]['timestamp'] = $timestamp;

        foreach ([null, $current->attributesToArray()] as $previous) {
            $events = $this->derive($current, $previous, $group);

            $this->assertCount(1, $events);
            $this->assertSame(ContainerEventType::CRASH, $events[0]['type']);
            $this->assertSame($timestamp, $events[0]['occurred_at']->toIso8601String());
            $this->assertSame('task-example-oom-one', $events[0]['source_ref']);
        }
    }

    public function test_failed_task_timestamp_is_used_when_container_has_no_finish_time(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [$group['containers'][2]];
        $group['containers'][0]['finished_at'] = null;
        $group['containers'][0]['oom_killed'] = false;
        $group['tasks'] = [$group['tasks'][2]];
        $group['tasks'][0]['timestamp'] = '2026-10-26T16:00:00Z';
        $events = $this->derive($current, null, $group);

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::CRASH, $events[0]['type']);
        $this->assertSame('2026-10-26T16:00:00+00:00', $events[0]['occurred_at']->toIso8601String());
    }

    public function test_rejected_task_with_only_timestamp_yields_crash(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [];
        $group['tasks'] = [$group['tasks'][2]];
        $group['tasks'][0]['state'] = 'rejected';
        $group['tasks'][0]['timestamp'] = '2026-10-26T16:00:00Z';
        $events = $this->derive($current, null, $group);

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::CRASH, $events[0]['type']);
        $this->assertSame('2026-10-26T16:00:00+00:00', $events[0]['occurred_at']->toIso8601String());
        $this->assertSame('task-example-oom-one', $events[0]['source_ref']);
    }

    public function test_future_task_timestamp_is_clamped_to_capture_time(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [];
        $group['tasks'] = [$group['tasks'][2]];
        $group['tasks'][0]['timestamp'] = '2099-01-01T00:00:00Z';
        $events = $this->derive($current, $current->attributesToArray(), $group);

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::CRASH, $events[0]['type']);
        $this->assertSame('2026-11-09T16:00:00+00:00', $events[0]['occurred_at']->toIso8601String());
        $this->assertSame('task-example-oom-one', $events[0]['source_ref']);
    }

    public function test_shutdown_task_yields_nothing(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $group['containers'] = [$group['containers'][1]];
        $group['containers'][0]['oom_killed'] = true;
        $group['tasks'] = [$group['tasks'][1]];

        $this->assertSame([], $this->derive($current, $current->attributesToArray(), $group));
    }

    public function test_event_dated_after_capture_is_clamped_to_capture_time(): void
    {
        $current = $this->swarm();
        $previous = $current->attributesToArray();
        $current->service_updated_at = '2099-01-01T00:00:00Z';
        $current->update_state = 'rollback_started';
        $current->health = 'unhealthy';
        $group = $this->group();
        $group['containers'][2]['finished_at'] = '2099-01-01T00:00:00Z';
        $events = $this->derive($current, $previous, $group);

        $this->assertCount(5, $events);
        foreach ($events as $event) {
            $this->assertSame('2026-11-09T16:00:00+00:00', $event['occurred_at']->toIso8601String());
        }
    }

    public function test_crash_events_are_capped_per_service_per_snapshot(): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $snapshot = $this->snapshot();
        $snapshot['containers'] = [];
        $snapshot['services'] = [$snapshot['services'][0]];
        $snapshot['tasks'] = [];
        $ingestor->ingest($server, $snapshot);

        for ($i = 0; $i < 5000; $i++) {
            $snapshot['tasks'][] = [
                'id' => 'task-example-failed-'.$i, 'service' => 'app-example',
                'desired_state' => 'shutdown', 'state' => 'failed', 'error' => 'Example failure',
                'timestamp' => $snapshot['captured_at'],
            ];
        }

        $result = $ingestor->ingest($server, $snapshot);

        $this->assertSame(20, $result->events);
        $this->assertSame(20, ContainerEvent::where('type', 'crash')->count());
        $this->assertSame(0, $ingestor->ingest($server, $snapshot)->events);
    }

    public function test_crash_event_cap_keeps_the_most_recent_failures(): void
    {
        $current = $this->swarm();
        $group = $this->group();
        $template = $group['containers'][2];
        $group['containers'] = [];
        $group['tasks'] = [];

        for ($i = 0; $i < 25; $i++) {
            $taskId = 'task-example-failed-'.$i;
            $group['containers'][] = [
                ...$template, 'id' => 'container-example-'.$i, 'swarm_task_id' => $taskId,
                'oom_killed' => false,
                'finished_at' => Carbon::parse('2026-11-09T15:59:00Z')->addSeconds($i)->toIso8601String(),
            ];
            $group['tasks'][] = ['id' => $taskId, 'state' => 'failed', 'error' => null];
        }

        $events = $this->derive($current, $current->attributesToArray(), $group);

        $this->assertCount(20, $events);
        $this->assertSame('task-example-failed-24', $events[0]['source_ref']);
        $this->assertSame('task-example-failed-5', $events[19]['source_ref']);
        $this->assertNotContains('task-example-failed-4', array_column($events, 'source_ref'));
    }

    public function test_first_and_later_snapshots_do_not_turn_task_history_without_known_time_into_crashes(): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $snapshot = $this->snapshot();
        $snapshot['containers'] = [[
            ...$snapshot['containers'][0], 'swarm_task_id' => 'task-example-history-0',
            'state' => 'exited', 'finished_at' => null, 'exit_code' => 1,
        ]];
        $snapshot['services'] = [$snapshot['services'][0]];
        $snapshot['tasks'] = [];

        for ($i = 0; $i < 5; $i++) {
            $snapshot['tasks'][] = [
                'id' => 'task-example-history-'.$i, 'service' => 'app-example',
                'desired_state' => 'shutdown', 'state' => $i % 2 === 0 ? 'failed' : 'rejected', 'error' => null,
            ];
        }

        $this->assertSame(0, $ingestor->ingest($server, $snapshot)->events);
        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $this->assertSame(0, $ingestor->ingest($server, $snapshot)->events);
        $this->assertSame(0, ContainerEvent::where('type', 'crash')->count());
    }

    public function test_starting_to_healthy_emits_no_recovered_event(): void
    {
        $current = ServerContainer::factory()->compose('shop-example')->create(['health' => 'healthy']);
        $previous = $current->attributesToArray();
        $previous['health'] = 'starting';

        $this->assertSame([], $this->derive($current, $previous, $this->group('web')));
    }

    public function test_unhealthy_to_healthy_emits_recovered_event(): void
    {
        $current = ServerContainer::factory()->compose('shop-example')->create(['health' => 'healthy']);
        $previous = $current->attributesToArray();
        $previous['health'] = 'unhealthy';
        $events = $this->derive($current, $previous, $this->group('web'));

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::RECOVERED, $events[0]['type']);
    }

    public function test_healthy_to_unhealthy_emits_unhealthy_event(): void
    {
        $current = ServerContainer::factory()->compose('shop-example')->create(['health' => 'unhealthy']);
        $previous = $current->attributesToArray();
        $previous['health'] = 'healthy';
        $events = $this->derive($current, $previous, $this->group('web'));

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::UNHEALTHY, $events[0]['type']);
    }

    public function test_health_event_identity_survives_pruning_and_replay(): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $snapshot = $this->snapshot();
        $snapshot['containers'] = $this->group('web')['containers'];
        $snapshot['services'] = [];
        $snapshot['tasks'] = [];
        $ingestor->ingest($server, $snapshot);

        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $snapshot['containers'][0]['health'] = 'unhealthy';
        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);
        $firstUnhealthy = ContainerEvent::where('type', 'unhealthy')->sole();

        $snapshot['captured_at'] = '2026-11-09T16:02:00Z';
        $snapshot['containers'][0]['health'] = 'healthy';
        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);
        $snapshot['captured_at'] = '2026-11-09T16:03:00Z';
        $snapshot['containers'][0]['health'] = 'unhealthy';
        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);

        // Leave the later unhealthy event: a count-based key would collide with it.
        ContainerEvent::where('occurred_at', '<', '2026-11-09 16:03:00')->delete();
        $snapshot['captured_at'] = '2026-11-09T16:04:00Z';
        $snapshot['containers'][0]['health'] = 'healthy';
        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);
        $snapshot['captured_at'] = '2026-11-09T16:05:00Z';
        $snapshot['containers'][0]['health'] = 'unhealthy';
        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);
        $this->assertNotSame($firstUnhealthy->source_ref, ContainerEvent::where('type', 'unhealthy')->latest('occurred_at')->firstOrFail()->source_ref);
        $this->assertSame(0, $ingestor->ingest($server, $snapshot)->events);
        $this->assertDatabaseCount('container_events', 3);

        $current = $server->containers()->sole();
        $previous = $current->attributesToArray();
        $previous['health'] = 'healthy';
        $group = [
            'captured_at' => $snapshot['captured_at'], 'containers' => $snapshot['containers'],
            'tasks' => [], 'service' => null,
        ];
        $beforePrune = $this->derive($current, $previous, $group)[0]['source_ref'];
        ContainerEvent::query()->delete();
        $this->assertSame($beforePrune, $this->derive($current, $previous, $group)[0]['source_ref']);
    }

    public function test_compose_restart_count_increase_yields_restart(): void
    {
        $current = ServerContainer::factory()->compose('shop-example')->create([
            'name' => 'web', 'container_id' => 'b00000000002', 'restart_count' => 3,
        ]);
        $previous = $current->attributesToArray();
        $previous['restart_count'] = 2;
        $events = $this->derive($current, $previous, $this->group('web'));

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::RESTART, $events[0]['type']);
        $this->assertSame('restart:b00000000002:3', $events[0]['source_ref']);
    }

    public function test_swarm_updated_at_change_yields_deploy(): void
    {
        $current = $this->swarm();
        $previous = $current->attributesToArray();
        $previous['service_updated_at'] = '2026-11-09T13:00:00Z';
        $events = $this->derive($current, $previous, $this->group());
        $deploys = array_values(array_filter($events, fn (array $event): bool => $event['type'] === ContainerEventType::DEPLOY));

        $this->assertCount(1, $deploys);
        $this->assertSame('deploy:2026-11-09T14:00:00+00:00', $deploys[0]['source_ref']);
    }

    public function test_compose_container_id_change_yields_deploy(): void
    {
        $current = ServerContainer::factory()->compose('shop-example')->create(['name' => 'web', 'container_id' => 'b00000000002']);
        $previous = $current->attributesToArray();
        $previous['container_id'] = 'b99999999999';
        $events = $this->derive($current, $previous, $this->group('web'));

        $this->assertCount(1, $events);
        $this->assertSame(ContainerEventType::DEPLOY, $events[0]['type']);
        $this->assertSame('deploy:b00000000002', $events[0]['source_ref']);

        $group = $this->group('web');
        $group['containers'][0]['state'] = 'exited';
        $group['containers'][0]['exit_code'] = 1;
        $this->assertNotContains(ContainerEventType::DEPLOY, array_column($this->derive($current, $previous, $group), 'type'));
    }

    public function test_rollback_state_yields_rollback(): void
    {
        $current = $this->swarm();
        $current->update_state = 'rollback_started';
        $events = $this->derive($current, $current->attributesToArray(), $this->group());
        $rollback = collect($events)->firstWhere('type', ContainerEventType::ROLLBACK);

        $this->assertNotNull($rollback);
        $this->assertSame('rollback:2026-11-09T14:00:00+00:00', $rollback['source_ref']);
    }

    public function test_replayed_snapshot_creates_no_new_event(): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $first = $ingestor->ingest($server, $this->snapshot());
        $count = ContainerEvent::count();
        $this->assertGreaterThan(0, $first->events);

        $this->travel(31)->seconds();
        $second = $ingestor->ingest($server, $this->snapshot());

        $this->assertSame(0, $second->events);
        $this->assertDatabaseCount('container_events', $count);
        $this->assertDatabaseCount('server_containers', 7);

        $after = json_decode(file_get_contents(base_path('tests/Fixtures/containers/snapshot-after-oom.json')), true, 512, JSON_THROW_ON_ERROR);
        $ingestor->ingest($server, $after);
        $this->assertSame(2, ContainerEvent::where('type', 'oom')->count());
        $this->assertDatabaseHas('container_events', ['type' => 'restart', 'source_ref' => 'restart:b00000000002:3']);
    }

    public function test_start_first_update_yields_single_deploy(): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $snapshot = $this->snapshot();
        $snapshot['containers'] = array_values(array_filter($snapshot['containers'], fn (array $row): bool => $row['state'] === 'running' && $row['swarm_service'] === 'app-example'));
        $snapshot['services'] = [$snapshot['services'][0]];
        $snapshot['tasks'] = [$snapshot['tasks'][0]];
        $ingestor->ingest($server, $snapshot);

        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $snapshot['services'][0]['updated_at'] = '2026-11-09T16:01:00Z';
        $snapshot['services'][0]['update_state'] = 'updating';
        $snapshot['services'][0]['replicas_running'] = 2;
        $replacement = $snapshot['containers'][0];
        $replacement['id'] = 'a00000000008';
        $replacement['swarm_task_id'] = 'task-example-replacement';
        $snapshot['containers'][] = $replacement;
        $snapshot['tasks'][] = ['id' => 'task-example-replacement', 'service' => 'app-example', 'desired_state' => 'running', 'state' => 'running', 'error' => null];
        $this->travel(31)->seconds();
        $ingestor->ingest($server, $snapshot);

        $snapshot['captured_at'] = '2026-11-09T16:02:00Z';
        $snapshot['containers'][0]['state'] = 'exited';
        $snapshot['containers'][0]['exit_code'] = 143;
        $snapshot['tasks'][0]['state'] = 'shutdown';
        $snapshot['tasks'][0]['desired_state'] = 'shutdown';
        $snapshot['services'][0]['replicas_running'] = 1;
        $snapshot['services'][0]['update_state'] = 'completed';
        $ingestor->ingest($server, $snapshot);

        $this->assertDatabaseCount('server_containers', 1);
        $this->assertDatabaseCount('container_events', 1);
        $this->assertSame(1, ContainerEvent::where('type', 'deploy')->count());
        $this->assertSame(222, ServerContainer::firstOrFail()->mem_used_mb);
    }

    public function test_same_container_oom_twice_with_different_finished_at_yields_two_events(): void
    {
        $this->assertRepeatedComposeFailureIsDeduplicated('oom', true, 137);
    }

    public function test_same_container_crash_twice_with_different_finished_at_yields_two_events(): void
    {
        $this->assertRepeatedComposeFailureIsDeduplicated('crash', false, 1);
    }

    private function assertRepeatedComposeFailureIsDeduplicated(string $type, bool $oomKilled, int $exitCode): void
    {
        $server = Server::factory()->withoutMonitoring()->create();
        $ingestor = app(ContainerSnapshotIngestor::class);
        $snapshot = $this->snapshot();
        $container = $this->group('web')['containers'][0];
        $container['state'] = 'exited';
        $container['oom_killed'] = $oomKilled;
        $container['exit_code'] = $exitCode;
        $container['finished_at'] = '2026-11-09T15:59:50Z';
        $snapshot['containers'] = [$container];
        $snapshot['services'] = [];
        $snapshot['tasks'] = [];

        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);

        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $snapshot['containers'][0]['finished_at'] = '2026-11-09T16:00:50Z';

        $this->assertSame(1, $ingestor->ingest($server, $snapshot)->events);
        $this->assertSame(2, ContainerEvent::where('type', $type)->count());
        $this->assertDatabaseCount('server_containers', 1);
        $this->assertSame(0, $ingestor->ingest($server, $snapshot)->events);
        $this->assertDatabaseCount('container_events', 2);
    }

    private function snapshot(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/containers/snapshot.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function swarm(): ServerContainer
    {
        return ServerContainer::factory()->swarm()->create([
            'name' => 'app-example', 'service_updated_at' => '2026-11-09T14:00:00Z',
        ]);
    }

    private function group(string $name = 'app-example'): array
    {
        $snapshot = $this->snapshot();

        return [
            'captured_at' => $snapshot['captured_at'],
            'containers' => array_values(array_filter($snapshot['containers'], fn (array $row): bool => $name === 'web' ? $row['compose_service'] === 'web' : $row['swarm_service'] === $name)),
            'tasks' => array_values(array_filter($snapshot['tasks'], fn (array $row): bool => $row['service'] === $name)),
            'service' => collect($snapshot['services'])->firstWhere('name', $name),
        ];
    }

    private function derive(ServerContainer $current, ?array $previousState, array $snapshotForKey): array
    {
        return app(ContainerEventDeriver::class)->derive($current, $previousState, $snapshotForKey);
    }
}
