<?php

namespace App\Services\Containers;

use App\Enums\ContainerEventType;
use App\Models\ServerContainer;
use Illuminate\Support\Carbon;

class ContainerEventDeriver
{
    public const MAX_CRASH_EVENTS_PER_SERVICE_PER_SNAPSHOT = 20;

    /**
     * @param  array{captured_at: string, containers: array, tasks: array, service: ?array}  $snapshotForKey
     * @return array<array{type: ContainerEventType, occurred_at: Carbon, exit_code: ?int, message: ?string, source_ref: string}>
     */
    public function derive(ServerContainer $current, ?array $previousState, array $snapshotForKey): array
    {
        $events = [];
        $capturedAt = Carbon::parse($snapshotForKey['captured_at']);
        $tasks = collect($snapshotForKey['tasks'])->keyBy('id');
        $containers = collect($snapshotForKey['containers']);

        foreach ($containers as $container) {
            $task = $tasks->get($container['swarm_task_id'] ?? '');
            if ($current->kind === 'swarm' && ($task['state'] ?? null) === 'shutdown') {
                continue;
            }

            $finishedAt = isset($container['finished_at']) ? Carbon::parse($container['finished_at']) : $capturedAt;
            $exitCode = isset($container['exit_code']) ? (int) $container['exit_code'] : null;
            $oomKilled = (bool) ($container['oom_killed'] ?? false);

            if ($container['state'] !== 'running' && $oomKilled) {
                $events[] = $this->event(ContainerEventType::OOM, $finishedAt, $container['id'].':'.$finishedAt->toIso8601String(), $exitCode);
            }

            if ($current->kind !== 'swarm' && $container['state'] === 'exited' && $exitCode !== null
                && ! in_array($exitCode, [0, 143], true) && ! $oomKilled) {
                $events[] = $this->event(ContainerEventType::CRASH, $finishedAt, $container['id'].':'.$finishedAt->toIso8601String(), $exitCode);
            }
        }

        if ($current->kind === 'swarm') {
            foreach ($tasks as $task) {
                if (! in_array($task['state'], ['failed', 'rejected'], true)) {
                    continue;
                }

                $container = $containers->firstWhere('swarm_task_id', $task['id']);
                $finishedAt = $container['finished_at'] ?? $task['timestamp'] ?? null;
                if ($finishedAt === null) {
                    continue;
                }

                $finishedAt = Carbon::parse($finishedAt);
                $exitCode = isset($container['exit_code']) ? (int) $container['exit_code'] : null;
                $events[] = $this->event(ContainerEventType::CRASH, $finishedAt, $task['id'], $exitCode, $task['error'] ?? null);
            }

            $updatedAt = $current->service_updated_at;
            $previousUpdatedAt = $previousState['service_updated_at'] ?? null;
            if ($previousState !== null && $updatedAt !== null
                && ($previousUpdatedAt === null || ! $updatedAt->equalTo(Carbon::parse($previousUpdatedAt)))) {
                $events[] = $this->event(ContainerEventType::DEPLOY, $updatedAt, 'deploy:'.$updatedAt->toIso8601String());
            }

            if (str_starts_with($current->update_state ?? '', 'rollback') && $updatedAt !== null) {
                $events[] = $this->event(ContainerEventType::ROLLBACK, $updatedAt, 'rollback:'.$updatedAt->toIso8601String());
            }
        } elseif ($previousState !== null) {
            $sameContainer = ($previousState['container_id'] ?? null) === $current->container_id;
            if ($current->restart_count > ($previousState['restart_count'] ?? 0)) {
                $events[] = $this->event(ContainerEventType::RESTART, $capturedAt, 'restart:'.$current->container_id.':'.$current->restart_count);
            }

            $hasFailure = collect($events)->contains(fn (array $event): bool => in_array($event['type'], [ContainerEventType::OOM, ContainerEventType::CRASH], true));
            if ($current->kind === 'compose' && ! $sameContainer && $current->container_id !== null && ! $hasFailure) {
                $events[] = $this->event(ContainerEventType::DEPLOY, $capturedAt, 'deploy:'.$current->container_id);
            }
        }

        if ($previousState !== null && ($previousState['health'] ?? 'none') !== $current->health) {
            $type = match ($current->health) {
                'unhealthy' => ContainerEventType::UNHEALTHY,
                'healthy' => ($previousState['health'] ?? null) === 'unhealthy' ? ContainerEventType::RECOVERED : null,
                default => null,
            };

            if ($type !== null) {
                $events[] = $this->event($type, $capturedAt, 'health:'.($current->container_id ?? 'none').':'.$capturedAt->toISOString());
            }
        }

        $crashes = collect($events)
            ->where('type', ContainerEventType::CRASH)
            ->sortByDesc('occurred_at')
            ->take(self::MAX_CRASH_EVENTS_PER_SERVICE_PER_SNAPSHOT);

        return collect($events)
            ->reject(fn (array $event): bool => $event['type'] === ContainerEventType::CRASH)
            ->concat($crashes)
            ->map(fn (array $event): array => [
                ...$event,
                // Preserve source identity while bounding every event timestamp.
                'occurred_at' => $event['occurred_at']->min($capturedAt),
            ])
            ->all();
    }

    private function event(ContainerEventType $type, Carbon $occurredAt, string $sourceRef, ?int $exitCode = null, ?string $message = null): array
    {
        return [
            'type' => $type,
            'occurred_at' => $occurredAt,
            'exit_code' => $exitCode,
            'message' => $message === null ? null : mb_substr($message, 0, 255),
            'source_ref' => strlen($sourceRef) > 64 ? hash('sha256', $sourceRef) : $sourceRef,
        ];
    }
}
