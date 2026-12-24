<?php

namespace App\Services\Containers;

use App\DTOs\ContainerIngestResult;
use App\Models\ContainerEvent;
use App\Models\Server;
use App\Models\ServerContainer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ContainerSnapshotIngestor
{
    public function __construct(private ContainerEventDeriver $deriver) {}

    public function ingest(Server $server, array $snapshot): ContainerIngestResult
    {
        return DB::transaction(function () use ($server, $snapshot): ContainerIngestResult {
            Server::withoutGlobalScopes()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            $capturedAt = Carbon::parse($snapshot['captured_at']);
            $groups = $this->groups($snapshot);
            $containers = collect();
            $eventCount = 0;

            foreach ($groups as $key => $group) {
                $current = ServerContainer::firstOrNew(['server_id' => $server->id, 'key' => $key]);
                $previous = $current->exists ? $current->attributesToArray() : null;
                $attributes = $this->aggregate($group, $current);
                $down = $attributes['kind'] === 'swarm' && $attributes['replicas_desired'] > 0 && $attributes['replicas_running'] === 0;
                $partial = $attributes['kind'] === 'swarm' && $attributes['replicas_running'] > 0 && $attributes['replicas_running'] < $attributes['replicas_desired'];
                // A compose container has no replicas: exited with an error is its "down".
                $failed = $attributes['kind'] === 'compose' && $attributes['state'] === 'exited'
                    && $attributes['exit_code'] !== null && (int) $attributes['exit_code'] !== 0;
                $memoryHigh = $attributes['mem_limit_mb'] !== null && $attributes['mem_limit_mb'] > 0
                    && $attributes['mem_used_mb'] >= $attributes['mem_limit_mb'] * (float) config('monitoring.container_health.memory_high_percent', 90) / 100;
                // docker stats reports CPU against one core: divide by the host core count to get its share.
                $hostCores = (int) ($snapshot['host']['nproc'] ?? 0);
                $cpuShare = $hostCores > 0 ? (float) $attributes['cpu_percent'] / $hostCores : null;
                $cpuHigh = $cpuShare !== null && $cpuShare >= (float) config('monitoring.container_health.cpu_sustained_host_percent', 50);
                $cpuStillHigh = $cpuShare !== null && $current->cpu_high_since !== null
                    && $cpuShare >= (float) config('monitoring.container_health.cpu_sustained_resolve_percent', 40);
                // A stopped container keeps its last Docker health status: only a running one counts.
                $unhealthy = $attributes['state'] === 'running' && $attributes['health'] === 'unhealthy';
                $newObservation = $current->last_seen_at === null || ! $capturedAt->equalTo($current->last_seen_at)
                    || $current->health !== $attributes['health'];
                $unhealthyStreak = (int) ($current->unhealthy_streak ?? 0) + ($newObservation ? 1 : 0);

                $current->fill([
                    ...$attributes,
                    'down_since' => $down || $failed ? ($current->down_since ?? $capturedAt) : null,
                    'partial_since' => $partial ? ($current->partial_since ?? $capturedAt) : null,
                    'mem_high_since' => $memoryHigh ? ($current->mem_high_since ?? $capturedAt) : null,
                    'cpu_high_since' => $cpuHigh ? ($current->cpu_high_since ?? $capturedAt) : ($cpuStillHigh ? $current->cpu_high_since : null),
                    'unhealthy_streak' => $unhealthy ? min(32767, $unhealthyStreak) : 0,
                    'last_seen_at' => $capturedAt,
                    'removed_at' => null,
                ]);
                $current->save();

                $latest = $current->metrics()->orderByDesc('captured_at')->first();
                if ($latest === null || $capturedAt->greaterThanOrEqualTo($latest->captured_at->copy()->addMinutes(5))) {
                    $current->metrics()->create([
                        'cpu_percent' => $current->cpu_percent,
                        'mem_used_mb' => $current->mem_used_mb,
                        'mem_limit_mb' => $current->mem_limit_mb,
                        'captured_at' => $capturedAt,
                    ]);
                }

                foreach ($this->deriver->derive($current, $previous, $group) as $event) {
                    $eventCount += ContainerEvent::insertOrIgnore([
                        'server_container_id' => $current->id,
                        'type' => $event['type']->value,
                        'occurred_at' => $event['occurred_at'],
                        'exit_code' => $event['exit_code'],
                        'message' => $event['message'],
                        'source_ref' => $event['source_ref'],
                        'created_at' => now(),
                    ]);
                }

                $containers->push($current);
            }

            ServerContainer::where('server_id', $server->id)->active()->whereNotIn('key', array_keys($groups))
                ->update(['removed_at' => now()]);

            Cache::put('containers:host:'.$server->id, [
                'mem_total_mb' => (int) $snapshot['host']['mem_total_mb'],
                'nproc' => (int) $snapshot['host']['nproc'],
                'captured_at' => $capturedAt->toIso8601String(),
            ], now()->addDay());

            return new ContainerIngestResult($containers->count(), $eventCount, $containers);
        });
    }

    private function groups(array $snapshot): array
    {
        $groups = [];
        foreach ($snapshot['services'] as $service) {
            $groups['swarm:'.$service['name']] = [
                'kind' => 'swarm', 'name' => $service['name'], 'project' => null,
                'service' => $service, 'containers' => [], 'tasks' => [], 'captured_at' => $snapshot['captured_at'],
            ];
        }

        foreach ($snapshot['containers'] as $container) {
            if (! empty($container['swarm_service'])) {
                $kind = 'swarm';
                $project = null;
                $name = $container['swarm_service'];
                $key = 'swarm:'.$name;
            } elseif (! empty($container['compose_project']) && ! empty($container['compose_service'])) {
                $kind = 'compose';
                $project = $container['compose_project'];
                $name = $container['compose_service'];
                $key = 'compose:'.$project.'/'.$name;
            } else {
                $kind = 'standalone';
                $project = null;
                $name = $container['name'];
                $key = 'container:'.$name;
            }

            $groups[$key] ??= [
                'kind' => $kind, 'name' => $name, 'project' => $project,
                'service' => null, 'containers' => [], 'tasks' => [], 'captured_at' => $snapshot['captured_at'],
            ];
            $groups[$key]['containers'][] = $container;
        }

        foreach ($groups as $key => $group) {
            if ($group['kind'] === 'swarm' && $group['service'] === null
                && ! collect($group['containers'])->contains('state', 'running')) {
                unset($groups[$key]);
            }
        }

        foreach ($snapshot['tasks'] as $task) {
            $key = 'swarm:'.$task['service'];
            if (isset($groups[$key])) {
                $groups[$key]['tasks'][] = $task;
            }
        }

        return $groups;
    }

    private function aggregate(array $group, ServerContainer $previous): array
    {
        $rows = collect($group['containers']);
        $running = $rows->where('state', 'running')->values();
        $primary = $running->first() ?? $rows->sortByDesc('started_at')->first();
        $swarm = $group['kind'] === 'swarm';
        $service = $group['service'];
        $desired = $swarm ? (int) ($service['replicas_desired'] ?? $running->count()) : null;
        $runningCount = $swarm ? (int) ($service['replicas_running'] ?? $running->count()) : null;
        $limit = $primary !== null
            ? (int) ($primary['mem_limit_mb'] ?? 0)
            : (int) ($previous->mem_limit_mb ?? 0);
        if ($swarm && $primary === null && $previous->replicas_desired > 0) {
            $limit = (int) ($limit / $previous->replicas_desired);
        }
        if ($swarm) {
            $limit *= $desired;
        } elseif ($running->isNotEmpty()) {
            $limit = $running->contains(fn (array $row): bool => empty($row['mem_limit_mb'])) ? 0 : (int) $running->sum('mem_limit_mb');
        }

        return [
            'kind' => $group['kind'],
            'project' => $group['project'],
            'name' => $group['name'],
            'image' => isset($primary['image']) ? explode('@', $primary['image'], 2)[0] : $previous->image,
            'image_size_mb' => $primary['image_size_mb'] ?? $previous->image_size_mb,
            'state' => $running->isNotEmpty() ? 'running' : ($primary['state'] ?? 'exited'),
            'health' => $this->health($running, $primary),
            'replicas_running' => $runningCount,
            'replicas_desired' => $desired,
            'update_state' => $service['update_state'] ?? null,
            'service_updated_at' => $service['updated_at'] ?? null,
            'container_id' => $swarm && $running->isEmpty() ? null : (isset($primary['id']) ? substr($primary['id'], 0, 12) : null),
            'restart_count' => (int) ($primary['restart_count'] ?? 0),
            'exit_code' => $primary['exit_code'] ?? null,
            'started_at' => $primary['started_at'] ?? null,
            'cpu_percent' => $running->sum('cpu_percent'),
            'mem_used_mb' => (int) $running->sum('mem_used_mb'),
            'mem_limit_mb' => $limit > 0 ? $limit : null,
        ];
    }

    private function health(Collection $running, ?array $primary): string
    {
        if ($running->isEmpty()) {
            return $primary['health'] ?? 'none';
        }

        foreach (['unhealthy', 'starting', 'healthy'] as $health) {
            if ($running->contains('health', $health)) {
                return $health;
            }
        }

        return 'none';
    }
}
