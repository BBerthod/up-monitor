<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\HeartbeatKind;
use App\Enums\HeartbeatPingStatus;
use App\Enums\InsightType;
use App\Models\Heartbeat;
use App\Models\HeartbeatPing;
use App\Models\Insight;

/**
 * Shapes the heartbeats of the current team for the /heartbeats page.
 *
 * Everything the page needs is loaded in a fixed number of queries whatever the
 * number of heartbeats: the recent pings, the latest successful ping and the open
 * failure alerts are each fetched once for all of them.
 *
 * STATE, IN PRIORITY ORDER
 * ────────────────────────
 *  paused  → the operator switched it off; nothing else matters.
 *  failed  → the job said it failed (open failure alert, or its latest finished
 *            ping is a fail). Louder than late: it did run.
 *  never   → no ping yet; unstarted, not overdue.
 *  late    → past its deadline.
 *  healthy → otherwise.
 * A small-backup warning does not change the state; it is exposed as `alert`.
 */
final class HeartbeatOverviewService
{
    /** Pings shown per heartbeat in the expandable area. */
    public const RECENT_PINGS = 10;

    /**
     * @return list<array<string, mixed>>
     */
    public function forCurrentTeam(): array
    {
        $heartbeats = Heartbeat::query()
            ->with('site:id,primary_domain')
            ->orderBy('name')
            ->get();

        if ($heartbeats->isEmpty()) {
            return [];
        }

        $ids = $heartbeats->modelKeys();

        $ranked = HeartbeatPing::query()
            ->selectRaw('heartbeat_pings.*, row_number() over (partition by heartbeat_id order by id desc) as rn')
            ->whereIn('heartbeat_id', $ids);

        $recent = HeartbeatPing::query()
            ->fromSub($ranked, 'heartbeat_pings')
            ->where('rn', '<=', self::RECENT_PINGS)
            ->orderByDesc('id')
            ->get()
            ->groupBy('heartbeat_id');

        $lastSuccess = HeartbeatPing::query()
            ->whereIn('heartbeat_id', $ids)
            ->where('status', HeartbeatPingStatus::SUCCESS->value)
            ->orderBy('heartbeat_id')
            ->orderByDesc('id')
            ->distinct('heartbeat_id')
            ->get()
            ->keyBy('heartbeat_id');

        // heartbeat_id => reason of its open failure alert ('failure' wins over 'size_drop').
        $alerts = [];
        $open = Insight::query()
            ->where('type', InsightType::HEARTBEAT_FAILED->value)
            ->whereNull('acknowledged_at')
            ->get(['id', 'payload']);

        foreach ($open as $insight) {
            $payload = $insight->payload ?? [];
            $heartbeatId = $payload['heartbeat_id'] ?? null;
            $reason = $payload['reason'] ?? 'failure';

            if ($heartbeatId === null) {
                continue;
            }

            if (($alerts[$heartbeatId] ?? null) !== 'failure') {
                $alerts[$heartbeatId] = $reason;
            }
        }

        return $heartbeats->map(function (Heartbeat $heartbeat) use ($recent, $lastSuccess, $alerts): array {
            $pings = $recent->get($heartbeat->id, collect());
            $latestFinished = $pings->first(fn (HeartbeatPing $p): bool => $p->status !== HeartbeatPingStatus::START);
            $alert = $alerts[$heartbeat->id] ?? null;
            $success = $lastSuccess->get($heartbeat->id);

            $failed = $alert === 'failure' || $latestFinished?->status === HeartbeatPingStatus::FAIL;

            $state = match (true) {
                ! $heartbeat->is_active => 'paused',
                $failed => 'failed',
                $heartbeat->last_ping_at === null => 'never',
                $heartbeat->isOverdue() => 'late',
                default => 'healthy',
            };

            return [
                'id' => $heartbeat->id,
                'name' => $heartbeat->name,
                'kind' => ($heartbeat->kind ?? HeartbeatKind::CRON)->value,
                'site_id' => $heartbeat->site_id,
                'site_name' => $heartbeat->site?->primary_domain,
                'expected_period_minutes' => $heartbeat->expected_period_minutes,
                'grace_minutes' => $heartbeat->grace_minutes,
                'is_active' => $heartbeat->is_active,
                'state' => $state,
                'alert' => $alert,
                'last_ping_at' => $heartbeat->last_ping_at?->toIso8601String(),
                'next_due_at' => $heartbeat->dueAt()?->toIso8601String(),
                'last_size_bytes' => $success?->size_bytes,
                'last_duration_seconds' => $success?->duration_seconds,
                'created_at' => $heartbeat->created_at?->toIso8601String(),
                'pings' => $pings->map(fn (HeartbeatPing $p): array => [
                    'id' => $p->id,
                    'status' => $p->status->value,
                    'duration_seconds' => $p->duration_seconds,
                    'size_bytes' => $p->size_bytes,
                    'exit_code' => $p->exit_code,
                    'message' => $p->message,
                    'created_at' => $p->created_at?->toIso8601String(),
                ])->values()->all(),
            ];
        })->values()->all();
    }
}
