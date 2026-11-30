<?php

namespace App\Http\Presenters;

use App\Enums\InsightSeverity;
use App\Models\ContainerEvent;
use App\Models\Insight;
use App\Models\ServerContainer;
use App\Models\ServerMetric;
use Illuminate\Support\Collection;

class ContainerPresenter
{
    public static function row(ServerContainer $c, Collection $insights, bool $stale, bool $deployed): array
    {
        $alert = $insights->sortBy(fn (Insight $i) => match ($i->severity) {
            InsightSeverity::CRITICAL => 0,
            InsightSeverity::WARNING => 1,
            default => 2,
        })->first();
        $severity = $alert?->severity->value;
        $status = match (true) {
            $severity === 'critical' => 'critical',
            $stale => 'stale',
            $severity === 'warning' => 'warning',
            $c->state !== 'running' && $alert === null => 'stopped',
            default => 'ok',
        };

        return [
            'id' => $c->id, 'key' => $c->key, 'kind' => $c->kind, 'group' => $c->group(),
            'project' => $c->project, 'name' => $c->name, 'image' => $c->image,
            'state' => $c->state, 'health' => $c->health,
            'replicas_running' => $c->replicas_running, 'replicas_desired' => $c->replicas_desired,
            'cpu_percent' => (float) $c->cpu_percent, 'mem_used_mb' => $c->mem_used_mb,
            'mem_limit_mb' => $c->mem_limit_mb, 'mem_ratio' => $c->memRatio(),
            'started_at' => $c->started_at?->toIso8601String(), 'status' => $status,
            'alert_title' => $alert?->title, 'recently_deployed' => $deployed,
            // The `site` relation must be eager-loaded by the caller (no N+1).
            'site' => $c->site === null ? null : [
                'id' => $c->site->id, 'name' => $c->site->alias, 'domain' => $c->site->resolvedPrimaryDomain(),
            ],
            'site_link_manual' => (bool) $c->site_link_manual,
        ];
    }

    public static function event(ContainerEvent $e): array
    {
        return [
            'id' => $e->id, 'container_id' => $e->server_container_id,
            'container_name' => $e->serverContainer->name, 'project' => $e->serverContainer->project,
            'type' => $e->type->value, 'occurred_at' => $e->occurred_at->toIso8601String(),
            'exit_code' => $e->exit_code, 'message' => $e->message,
        ];
    }

    public static function summary(Collection $rows, ?string $capturedAt, bool $stale): array
    {
        return [
            'total' => $rows->count(), 'running' => $rows->where('state', 'running')->count(),
            'critical' => $rows->where('status', 'critical')->count(),
            'warning' => $rows->where('status', 'warning')->count(),
            'healthy' => $rows->where('health', 'healthy')->count(),
            'with_healthcheck' => $rows->filter(fn ($r) => in_array($r['health'], ['healthy', 'unhealthy', 'starting'], true))->count(),
            'no_limit' => $rows->whereNull('mem_ratio')->count(),
            'stopped' => $rows->where('state', '!=', 'running')->count(),
            // Inventory stores services, never historical Swarm tasks.
            'hidden_tasks' => 0, 'captured_at' => $capturedAt, 'stale' => $stale,
        ];
    }

    public static function host(Collection $rows, array $host, ?ServerMetric $metric): array
    {
        return [
            'mem_total_mb' => isset($host['mem_total_mb']) ? (int) $host['mem_total_mb'] : null,
            'containers_mem_mb' => $rows->isEmpty() ? null : (int) $rows->sum('mem_used_mb'),
            'nproc' => isset($host['nproc']) ? (int) $host['nproc'] : null,
            'load_avg_1' => $metric?->load_avg_1 !== null ? (float) $metric->load_avg_1 : null,
            'disk_used_gb' => $metric?->disk_used_gb, 'disk_total_gb' => $metric?->disk_total_gb,
        ];
    }
}
