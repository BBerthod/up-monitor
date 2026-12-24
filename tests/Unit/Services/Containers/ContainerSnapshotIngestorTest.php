<?php

namespace Tests\Unit\Services\Containers;

use App\Models\ContainerMetric;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Services\Containers\ContainerSnapshotIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ContainerSnapshotIngestorTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->server = Server::factory()->withoutMonitoring()->create();
    }

    public function test_aggregates_swarm_replicas(): void
    {
        $result = app(ContainerSnapshotIngestor::class)->ingest($this->server, $this->snapshot());
        $container = $result->containers->firstWhere('key', 'swarm:app-replicas');

        $this->assertSame(7, $result->services);
        $this->assertSame('0.80', $container->cpu_percent);
        $this->assertSame(320, $container->mem_used_mb);
        $this->assertSame(1024, $container->mem_limit_mb);
        $this->assertSame(2, $container->replicas_running);
        $this->assertSame(2, $container->replicas_desired);
    }

    public function test_builds_compose_and_standalone_keys(): void
    {
        $this->ingest();

        $this->assertDatabaseHas('server_containers', ['key' => 'compose:shop-example/db', 'kind' => 'compose', 'project' => 'shop-example', 'name' => 'db']);
        $this->assertDatabaseHas('server_containers', ['key' => 'container:tool-example', 'kind' => 'standalone', 'project' => null]);
    }

    public function test_ignores_stopped_swarm_tasks_as_services(): void
    {
        $this->ingest();

        $this->assertDatabaseCount('server_containers', 7);
        $this->assertSame(3, ServerContainer::where('kind', 'swarm')->count());
        $this->assertDatabaseMissing('server_containers', ['name' => 'app-example.1.task-example-shutdown']);
        $this->assertSame(222, ServerContainer::where('key', 'swarm:app-example')->firstOrFail()->mem_used_mb);

        $snapshot = $this->snapshot();
        $snapshot['services'] = [];
        $snapshot['containers'] = array_values(array_filter($snapshot['containers'], fn (array $row): bool => $row['swarm_task_id'] === 'task-example-shutdown'));
        $this->ingest($snapshot);
        $this->assertSame(0, ServerContainer::active()->count());
    }

    public function test_marks_missing_services_removed_and_restores_them(): void
    {
        $this->ingest();
        $snapshot = $this->snapshot();
        $snapshot['containers'] = array_values(array_filter($snapshot['containers'], fn (array $row): bool => $row['name'] !== 'tool-example'));
        $this->ingest($snapshot);

        $container = ServerContainer::where('key', 'container:tool-example')->firstOrFail();
        $this->assertNotNull($container->removed_at);
        $this->assertSame(6, ServerContainer::active()->count());

        $this->ingest();
        $this->assertNull($container->fresh()->removed_at);
        $this->assertSame(7, ServerContainer::active()->count());
    }

    public function test_converts_zero_limit_to_null(): void
    {
        $this->ingest();

        $this->assertNull(ServerContainer::where('key', 'swarm:mysql-example')->firstOrFail()->mem_limit_mb);
    }

    public function test_strips_image_digest(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['containers'][0]['image'] = 'registry/app-example:latest@sha256:'.str_repeat('a', 64);
        $this->ingest($snapshot);

        $this->assertSame('registry/app-example:latest', ServerContainer::where('key', 'swarm:app-example')->firstOrFail()->image);
    }

    public function test_samples_metrics_every_five_minutes(): void
    {
        $this->ingest();
        $snapshot = $this->snapshot();
        $snapshot['captured_at'] = Carbon::parse($snapshot['captured_at'])->addMinute()->toIso8601String();
        $this->ingest($snapshot);
        $this->assertDatabaseCount('container_metrics', 7);

        $snapshot['captured_at'] = '2026-11-09T16:05:00Z';
        $this->ingest($snapshot);
        $this->assertDatabaseCount('container_metrics', 14);
        $this->assertSame(2, ContainerMetric::where('server_container_id', ServerContainer::where('key', 'swarm:app-example')->firstOrFail()->id)->count());
    }

    public function test_tracks_condition_timestamps(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['services'][0]['replicas_running'] = 0;
        $snapshot['containers'] = array_values(array_filter($snapshot['containers'], fn (array $row): bool => $row['swarm_service'] !== 'app-example' || $row['state'] !== 'running'));
        $snapshot['containers'][3]['health'] = 'unhealthy';
        $snapshot['containers'][3]['mem_used_mb'] = 950;
        $this->ingest($snapshot);

        $down = ServerContainer::where('key', 'swarm:app-example')->firstOrFail();
        $db = ServerContainer::where('key', 'compose:shop-example/db')->firstOrFail();
        $this->assertNotNull($down->down_since);
        $this->assertSame(1, $db->unhealthy_streak);
        $this->assertNotNull($db->mem_high_since);
        $since = $db->mem_high_since->toIso8601String();
        $this->ingest($snapshot);
        $this->assertSame(1, $db->fresh()->unhealthy_streak);

        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $this->ingest($snapshot);
        $this->assertSame(2, $db->fresh()->unhealthy_streak);
        $this->assertSame($since, $db->fresh()->mem_high_since->toIso8601String());

        $this->ingest();
        $this->assertNull($down->fresh()->down_since);
        $this->assertSame(0, $db->fresh()->unhealthy_streak);
        $this->assertNull($db->fresh()->mem_high_since);

        $snapshot = $this->snapshot();
        $snapshot['services'][1]['replicas_running'] = 1;
        $snapshot['containers'] = array_values(array_filter($snapshot['containers'], fn (array $row): bool => $row['id'] !== 'a00000000003'));
        $this->ingest($snapshot);
        $partial = ServerContainer::where('key', 'swarm:app-replicas')->firstOrFail();
        $this->assertNotNull($partial->partial_since);
        $this->ingest();
        $this->assertNull($partial->fresh()->partial_since);

        config()->set('monitoring.container_health.memory_high_percent', 85);
        $this->ingest();
        $this->assertNotNull($db->fresh()->mem_high_since);
    }

    public function test_tracks_sustained_cpu_share_of_the_host_with_hysteresis(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['host']['nproc'] = 8;
        $setCpu = function (float $percent) use (&$snapshot): void {
            $snapshot['containers'][4]['cpu_percent'] = $percent;
        };
        $key = 'compose:shop-example/db';

        $setCpu(399.0); // 49.9 % of 8 cores: under the trigger.
        $this->ingest($snapshot);
        $this->assertNull(ServerContainer::where('key', $key)->firstOrFail()->cpu_high_since);

        $setCpu(400.0); // Exactly 50 %.
        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $this->ingest($snapshot);
        $since = ServerContainer::where('key', $key)->firstOrFail()->cpu_high_since;
        $this->assertNotNull($since);
        $this->assertTrue($since->equalTo(Carbon::parse('2026-11-09T16:01:00Z')));

        $setCpu(330.0); // 41.25 %: between the two thresholds, the clock keeps running.
        $snapshot['captured_at'] = '2026-11-09T16:05:00Z';
        $this->ingest($snapshot);
        $this->assertSame($since->toIso8601String(), ServerContainer::where('key', $key)->firstOrFail()->cpu_high_since->toIso8601String());

        $setCpu(319.0); // 39.9 %: under the resolve threshold.
        $snapshot['captured_at'] = '2026-11-09T16:06:00Z';
        $this->ingest($snapshot);
        $this->assertNull(ServerContainer::where('key', $key)->firstOrFail()->cpu_high_since);

        $setCpu(330.0); // Between the thresholds without a running clock: it does not start.
        $snapshot['captured_at'] = '2026-11-09T16:07:00Z';
        $this->ingest($snapshot);
        $this->assertNull(ServerContainer::where('key', $key)->firstOrFail()->cpu_high_since);
    }

    public function test_sustained_cpu_clock_is_cleared_when_the_host_core_count_is_unknown(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['host']['nproc'] = 8;
        $snapshot['containers'][4]['cpu_percent'] = 400.0;
        $this->ingest($snapshot);
        $this->assertNotNull(ServerContainer::where('key', 'compose:shop-example/db')->firstOrFail()->cpu_high_since);

        $snapshot['host']['nproc'] = 0;
        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $this->ingest($snapshot);
        $this->assertNull(ServerContainer::where('key', 'compose:shop-example/db')->firstOrFail()->cpu_high_since);
    }

    public function test_stopped_container_does_not_build_an_unhealthy_streak(): void
    {
        $snapshot = $this->snapshot();
        foreach ($snapshot['containers'] as &$row) {
            if (($row['compose_service'] ?? null) === 'db') {
                $row['state'] = 'exited';
                $row['health'] = 'unhealthy';
            }
        }
        unset($row);

        $this->ingest($snapshot);
        $snapshot['captured_at'] = '2026-11-09T16:01:00Z';
        $this->ingest($snapshot);

        $db = ServerContainer::where('key', 'compose:shop-example/db')->firstOrFail();
        $this->assertSame('exited', $db->state);
        $this->assertSame('unhealthy', $db->health);
        $this->assertSame(0, $db->unhealthy_streak);
    }

    private function snapshot(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/containers/snapshot.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function ingest(?array $snapshot = null): void
    {
        app(ContainerSnapshotIngestor::class)->ingest($this->server, $snapshot ?? $this->snapshot());
    }
}
