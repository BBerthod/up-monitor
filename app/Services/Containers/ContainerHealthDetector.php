<?php

namespace App\Services\Containers;

use App\Enums\ContainerEventType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Services\SeoAlertService;
use App\Services\TriageService;
use App\Support\AlertDuration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ContainerHealthDetector
{
    public const RULES = [
        'service_down', 'replicas_partial', 'crash_loop', 'oom', 'oom_repeated',
        'unhealthy', 'memory_high', 'memory_unbounded', 'cpu_sustained', 'rollback', 'stopped_failed',
    ];

    /**
     * @param  Collection<int, ServerContainer>  $containers
     */
    public function evaluate(Server $server, Collection $containers): int
    {
        // Use the same server lock as ingestion, so concurrent evaluations cannot
        // both create the first open insight for a container/rule.
        return DB::transaction(function () use ($server, $containers): int {
            Server::withoutGlobalScopes()->whereKey($server->id)->lockForUpdate()->firstOrFail();
            $created = 0;

            // Removed services are absent from the ingestor's result collection.
            foreach ($server->containers()->whereNotNull('removed_at')->get() as $removed) {
                $this->resolveAlerts($server, $removed);
            }

            // A newer snapshot may have committed between ingestion and this
            // evaluation. Read the current rows after taking the server lock.
            $current = $server->containers()->whereKey($containers->pluck('id'))->get();
            foreach ($current as $container) {
                if ($container->removed_at !== null) {
                    $this->resolveAlerts($server, $container);

                    continue;
                }

                foreach ($this->assess($container) as $rule => $state) {
                    if (! $state['triggered']) {
                        if ($state['resolve']) {
                            $this->resolveAlerts($server, $container, $rule);
                        }

                        continue;
                    }

                    // A rollback that leaves the service down is one incident, told by service_down.
                    if ($rule === 'rollback' && $state['held']
                        && ! $this->openAlerts($server->id, $container->key, $rule)->exists()) {
                        continue;
                    }

                    // Nor a second alert for a restart while the outage is still open
                    // (service_down is evaluated first, so this reads its current state).
                    if ($rule === 'unhealthy'
                        && $this->openAlerts($server->id, $container->key, 'service_down')->exists()
                        && ! $this->openAlerts($server->id, $container->key, $rule)->exists()) {
                        continue;
                    }

                    $created += $this->refreshOrCreateAlert($server, $container, $rule, $state);

                    if ($rule === 'service_down') {
                        $this->supersedeRollback($server, $container);
                    }
                }
            }

            return $created;
        });
    }

    /**
     * @return array<array{rule:string, label:string, when:string, status:'triggered'|'ok', severity:?string}>
     */
    public function ruleStates(ServerContainer $c): array
    {
        $states = [];
        foreach ($this->assess($c) as $rule => $state) {
            // Some rules have a lower recovery threshold than their trigger.
            $triggered = $c->removed_at === null && ($state['triggered']
                || (! $state['resolve'] && $this->openAlerts($c->server_id, $c->key, $rule)->exists()));
            $states[] = [
                'rule' => $rule,
                'label' => $state['label'],
                'when' => $state['when'],
                'status' => $triggered ? 'triggered' : 'ok',
                'severity' => $triggered ? $state['severity'] : null,
            ];
        }

        return $states;
    }

    /**
     * Keep trigger and recovery conditions separate: fewer than three recent
     * crashes does not mean a previously detected crash loop has recovered.
     *
     * @return array<string, array<string, mixed>>
     */
    private function assess(ServerContainer $c): array
    {
        $cfg = config('monitoring.container_health');
        $now = now();
        $windowMinutes = max(7 * 24 * 60, $cfg['oom_window_hours'] * 60, $cfg['crash_loop_minutes']);
        $events = $c->events()->whereBetween('occurred_at', [$now->copy()->subMinutes($windowMinutes), $now])
            ->whereIn('type', [ContainerEventType::CRASH->value, ContainerEventType::RESTART->value, ContainerEventType::OOM->value])
            ->get();
        $count = fn (array $types, $since): int => $events
            ->filter(fn ($e): bool => in_array($e->type, $types, true) && $e->occurred_at->gt($since))->count();
        $crashes = $count([ContainerEventType::CRASH, ContainerEventType::RESTART], $now->copy()->subMinutes($cfg['crash_loop_minutes']));
        $ooms = $count([ContainerEventType::OOM], $now->copy()->subHours($cfg['oom_window_hours']));
        $hourOoms = $count([ContainerEventType::OOM], $now->copy()->subHour());
        $weekOoms = $count([ContainerEventType::OOM], $now->copy()->subDays(7));
        $repeated = $hourOoms >= $cfg['oom_repeat_hour_count'] || $weekOoms >= $cfg['oom_repeat_week_count'];
        $deploy = $c->events()->where('type', ContainerEventType::DEPLOY->value)
            ->where('occurred_at', '<=', $now)->latest('occurred_at')->first();
        $rollback = $c->events()->where('type', ContainerEventType::ROLLBACK->value)
            ->where('occurred_at', '<=', $now)->latest('occurred_at')->first();
        $grace = $c->update_state === 'updating'
            || ($deploy !== null && $deploy->occurred_at->gt($now->copy()->subMinutes($cfg['deploy_grace_minutes'])));
        $swarm = $c->kind === 'swarm';
        $down = $swarm && $c->replicas_desired > 0 && $c->replicas_running === 0;
        $partial = $swarm && $c->replicas_running > 0 && $c->replicas_running < $c->replicas_desired;
        $downMinutes = $c->down_since?->diffInSeconds($now) / 60;
        $partialMinutes = $c->partial_since?->diffInSeconds($now) / 60;
        $memoryMinutes = $c->mem_high_since?->diffInSeconds($now) / 60;
        // Do not use memRatio(): it rounds to two decimals before comparison.
        $memoryPercent = $c->mem_limit_mb > 0 ? 100 * $c->mem_used_mb / $c->mem_limit_mb : null;
        $memoryHigh = $memoryPercent !== null && $memoryPercent >= $cfg['memory_high_percent'];
        // Without a limit, memory_high is blind: compare with the host memory the ingestor caches.
        $unbounded = ! ($c->mem_limit_mb > 0);
        $hostMemoryMb = $unbounded ? (int) (Cache::get("containers:host:{$c->server_id}")['mem_total_mb'] ?? 0) : 0;
        $hostShare = $hostMemoryMb > 0 ? 100 * $c->mem_used_mb / $hostMemoryMb : null;
        // docker stats CPU is relative to one core: the host share needs the core count the ingestor caches.
        $hostCores = (int) (Cache::get("containers:host:{$c->server_id}")['nproc'] ?? 0);
        $cpuShare = $hostCores > 0 ? (float) $c->cpu_percent / $hostCores : null;
        $cpuMinutes = $c->cpu_high_since?->diffInSeconds($now) / 60;
        $rollbackRecovered = $rollback === null || ($c->update_state === 'completed'
            && $deploy !== null && $deploy->occurred_at->gt($rollback->occurred_at));
        $rollbackAcknowledged = $rollback !== null && Insight::withoutGlobalScopes()
            ->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('payload->server_id', $c->server_id)->where('payload->container_key', $c->key)
            ->where('payload->rule', 'rollback')->whereNotNull('acknowledged_at')
            // Closed in favour of service_down, not dismissed by anyone.
            ->whereNull('payload->superseded_by')
            ->where('acknowledged_at', '>=', $rollback->occurred_at)->exists();
        // No new rollback alert while the service is down, nor afterwards when an outage
        // already reported it (service_down open, or resolved since the rollback). The
        // rule itself stays triggered: ruleStates() shows the true state.
        $rollbackHeld = $rollback !== null && ($down || Insight::withoutGlobalScopes()
            ->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('payload->server_id', $c->server_id)->where('payload->container_key', $c->key)
            ->where('payload->rule', 'service_down')
            ->where(fn ($q) => $q->whereNull('acknowledged_at')->orWhere('acknowledged_at', '>=', $rollback->occurred_at))
            ->exists());
        $failed = $c->kind === 'compose' && $c->state === 'exited' && $c->exit_code !== null && $c->exit_code !== 0;
        $siblingRunning = $failed && $c->project !== null && ServerContainer::where('server_id', $c->server_id)
            ->active()->where('kind', 'compose')->where('project', $c->project)
            ->where('id', '!=', $c->id)->where('state', 'running')->exists();

        $state = fn (string $label, string $when, bool $triggered, bool $resolve, InsightSeverity $severity, mixed $value, mixed $threshold): array => compact(
            'label', 'when', 'triggered', 'resolve', 'value', 'threshold',
        ) + ['severity' => $severity->value];

        return [
            'service_down' => $state(
                'Service down',
                "0 replicas for ≥ {$cfg['down_minutes']} min",
                $down && ! $grace && $c->down_since !== null && $downMinutes >= $cfg['down_minutes'],
                ! $down, InsightSeverity::CRITICAL, round($downMinutes, 2), $cfg['down_minutes'],
            ),
            'replicas_partial' => $state(
                'Missing replicas',
                "Partial replicas for ≥ {$cfg['partial_minutes']} min",
                $partial && ! $grace && $c->partial_since !== null && $partialMinutes >= $cfg['partial_minutes'],
                ! $swarm || $c->replicas_running >= $c->replicas_desired,
                InsightSeverity::WARNING, round($partialMinutes, 2), $cfg['partial_minutes'],
            ),
            'crash_loop' => $state(
                'Crash loop',
                "≥ {$cfg['crash_loop_count']} crashes/restarts in {$cfg['crash_loop_minutes']} min",
                $crashes >= $cfg['crash_loop_count'], $crashes === 0, InsightSeverity::CRITICAL, $crashes, $cfg['crash_loop_count'],
            ),
            'oom' => $state(
                'Out of memory',
                "OOM in the last {$cfg['oom_window_hours']} h",
                $ooms > 0 && ! $repeated, $ooms === 0 || $repeated, InsightSeverity::WARNING, $ooms, 1,
            ),
            'oom_repeated' => $state(
                'Repeated OOM',
                "≥ {$cfg['oom_repeat_hour_count']} OOM/h or ≥ {$cfg['oom_repeat_week_count']} OOM/7 days",
                $repeated, ! $repeated, InsightSeverity::CRITICAL,
                ['hour' => $hourOoms, 'week' => $weekOoms], ['hour' => $cfg['oom_repeat_hour_count'], 'week' => $cfg['oom_repeat_week_count']],
            ),
            'unhealthy' => $state(
                'Unhealthy',
                "≥ {$cfg['unhealthy_streak']} unhealthy snapshots",
                $c->state === 'running' && $c->health === 'unhealthy' && $c->unhealthy_streak >= $cfg['unhealthy_streak'],
                $c->state !== 'running' || $c->health !== 'unhealthy', InsightSeverity::WARNING, $c->unhealthy_streak, $cfg['unhealthy_streak'],
            ),
            'memory_high' => $state(
                'High memory',
                "≥ {$cfg['memory_high_percent']}% for ≥ {$cfg['memory_high_minutes']} min",
                $memoryHigh && $c->mem_high_since !== null && $memoryMinutes >= $cfg['memory_high_minutes'],
                ! $memoryHigh, InsightSeverity::WARNING, $memoryPercent === null ? null : round($memoryPercent, 2), $cfg['memory_high_percent'],
            ),
            'memory_unbounded' => $state(
                'No memory limit',
                "No limit and ≥ {$cfg['memory_unbounded_host_percent']}% of host memory",
                $unbounded && $hostShare !== null && $hostShare >= $cfg['memory_unbounded_host_percent'],
                ! $unbounded || ($hostShare !== null && $hostShare < $cfg['memory_unbounded_resolve_percent']),
                InsightSeverity::WARNING, $hostShare === null ? null : round($hostShare, 2), $cfg['memory_unbounded_host_percent'],
            ),
            'cpu_sustained' => $state(
                'Sustained high CPU',
                "≥ {$cfg['cpu_sustained_host_percent']}% of host CPU for ≥ {$cfg['cpu_sustained_minutes']} min",
                $cpuShare !== null && $cpuShare >= $cfg['cpu_sustained_resolve_percent'] && ! $grace
                    && $c->cpu_high_since !== null && $cpuMinutes >= $cfg['cpu_sustained_minutes'],
                $cpuShare !== null && $cpuShare < $cfg['cpu_sustained_resolve_percent'],
                InsightSeverity::WARNING, $cpuShare === null ? null : round($cpuShare, 1), $cfg['cpu_sustained_host_percent'],
            ),
            'rollback' => $state(
                'Deployment rollback',
                'Rollback until a new deployment completes',
                ! $rollbackRecovered && ! $rollbackAcknowledged, $rollbackRecovered || $rollbackAcknowledged,
                InsightSeverity::CRITICAL, $c->update_state, 'completed after a new deployment',
            ) + ['held' => $rollbackHeld],
            // A recreation (stack or Docker restart) exits with an error for a minute or two.
            'stopped_failed' => $state(
                'Service stopped',
                "Exited with an error for ≥ {$cfg['down_minutes']} min while a project service runs",
                $failed && $siblingRunning && $c->down_since !== null && $downMinutes >= $cfg['down_minutes'],
                $c->state === 'running' || $c->kind !== 'compose' || $c->exit_code === 0,
                InsightSeverity::WARNING, $c->exit_code, 0,
            ),
        ];
    }

    private function openAlerts(int $serverId, string $key, ?string $rule = null): Builder
    {
        return Insight::openUnacknowledgedOfType(InsightType::CONTAINER_HEALTH, fn ($q) => $q
            ->where('payload->server_id', $serverId)
            ->where('payload->container_key', $key)
            ->when($rule !== null, fn ($q) => $q->where('payload->rule', $rule)));
    }

    private function refreshOrCreateAlert(Server $server, ServerContainer $c, string $rule, array $state): int
    {
        $attributes = [
            'team_id' => $server->team_id,
            'site' => $server->name,
            'server_id' => $server->id,
            'site_id' => $c->site_id,
            'monitor_id' => null,
            'type' => InsightType::CONTAINER_HEALTH->value,
            'severity' => $state['severity'],
            'title' => "Container {$c->name}: {$state['label']}",
            'payload' => [
                'rule' => $rule, 'server_id' => $server->id, 'server_name' => $server->name,
                'container_key' => $c->key, 'container_name' => $c->name, 'project' => $c->project,
                'value' => $state['value'], 'threshold' => $state['threshold'],
            ],
            'impact_score' => InsightType::CONTAINER_HEALTH->businessWeight(),
        ];
        $existing = $this->openAlerts($server->id, $c->key, $rule)->oldest('detected_at')->first();
        if ($existing !== null) {
            $existing->update($attributes);

            return 0;
        }
        Insight::create($attributes + ['detected_at' => now()]);

        return 1;
    }

    /**
     * Close an open rollback alert once service_down reports the outage. No recovery
     * message: nothing recovered.
     */
    private function supersedeRollback(Server $server, ServerContainer $c): void
    {
        foreach ($this->openAlerts($server->id, $c->key, 'rollback')->lockForUpdate()->get() as $alert) {
            $alert->update([
                'acknowledged_at' => now(),
                'payload' => $alert->payload + ['superseded_by' => 'service_down'],
            ]);
        }
    }

    private function resolveAlerts(Server $server, ServerContainer $c, ?string $rule = null): void
    {
        $affected = DB::transaction(function () use ($server, $c, $rule): int {
            $alerts = $this->openAlerts($server->id, $c->key, $rule)->lockForUpdate()->get();
            if ($alerts->isEmpty()) {
                return 0;
            }
            $resolvedAt = now();
            Insight::withoutGlobalScopes()->whereIn('id', $alerts->modelKeys())->update(['acknowledged_at' => $resolvedAt]);
            foreach ($alerts as $alert) {
                if ($alert->notified_at === null) {
                    continue;
                }
                $alert->acknowledged_at = $resolvedAt;
                $duration = AlertDuration::format($alert->detected_at ?? $resolvedAt, $resolvedAt);
                app(SeoAlertService::class)->dispatchRecovery($alert, sprintf(
                    'Container %s: %s back to normal (alert open for %s)',
                    $c->name, $alert->payload['rule'], $duration,
                ));
            }

            return $alerts->count();
        });
        if ($affected > 0) {
            Cache::forget(TriageService::cacheKey($server->team_id));
        }
    }
}
