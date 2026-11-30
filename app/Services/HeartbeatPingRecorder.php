<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\HeartbeatKind;
use App\Enums\HeartbeatPingStatus;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Support\AlertDuration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records a ping and keeps the heartbeat's alerts in line with what it said.
 *
 * WHAT A PING CAN SAY
 * ───────────────────
 *  - start:   the job began. Recorded for its duration, nothing else — the job
 *             has not reported anything yet, so neither the deadline nor any
 *             alert moves.
 *  - success: the job finished. Re-arms the deadline, closes a missed-ping alert
 *             and a failure alert, and (for a backup) judges the archive size.
 *  - fail:    the job ran and said it failed. The deadline is re-armed too —
 *             silence is not what is wrong here — but a HEARTBEAT_FAILED
 *             insight is opened and stays open until a success.
 *
 * WHY A SMALL BACKUP IS AN ALERT
 * ──────────────────────────────
 * A dump that fails loudly is easy. The dangerous one exits 0 and writes an
 * empty archive, which looks like a perfect run until the day it is restored.
 * The size is the one signal that exposes it, so a success far below the median
 * of the recent ones is raised as a warning.
 *
 * IDEMPOTENCE
 * ───────────
 * One open HEARTBEAT_FAILED insight per (heartbeat, reason). The heartbeat row
 * is locked for the duration of a ping so two concurrent failures cannot each
 * conclude "none is open" and both create one.
 */
final class HeartbeatPingRecorder
{
    /** Previous successful sizes used as the baseline, and the minimum needed to trust it. */
    private const BASELINE_RUNS = 5;

    private const MIN_BASELINE_RUNS = 3;

    /**
     * @param  array{duration_seconds?: int|null, size_bytes?: int|null, exit_code?: int|null, message?: string|null}  $data
     * @return bool true when this ping ended an outage (late, missed or failed)
     */
    public function record(Heartbeat $heartbeat, HeartbeatPingStatus $status, array $data = []): bool
    {
        return DB::transaction(function () use ($heartbeat, $status, $data): bool {
            // Serialise pings of one heartbeat, then read its state under the lock.
            Heartbeat::withoutGlobalScopes()->whereKey($heartbeat->id)->lockForUpdate()->value('id');
            $heartbeat->refresh();

            $ping = $heartbeat->pings()->create([
                'status' => $status,
                'duration_seconds' => $data['duration_seconds'] ?? null,
                'size_bytes' => $data['size_bytes'] ?? null,
                'exit_code' => $data['exit_code'] ?? null,
                'message' => $data['message'] ?? null,
            ]);

            if ($status === HeartbeatPingStatus::START) {
                return false;
            }

            $wasOverdue = $heartbeat->isOverdue();
            $wasAlerted = $heartbeat->alerted_at !== null;

            $heartbeat->forceFill([
                'last_ping_at' => now(),
                // Clearing the alert stamp is what arms the next outage: while it
                // is set the sweep stays quiet, so leaving it would silence the
                // heartbeat for good after its first miss.
                'alerted_at' => null,
            ])->save();

            $recovered = $wasOverdue || $wasAlerted;

            if ($wasAlerted) {
                $resolved = $this->resolveOpen(
                    $heartbeat,
                    InsightType::HEARTBEAT_MISSED,
                    null,
                    'Heartbeat %s: back to normal (alert open for %s)',
                );

                Log::info('HeartbeatPingRecorder: heartbeat recovered', [
                    'heartbeat_id' => $heartbeat->id,
                    'name' => $heartbeat->name,
                    'insights_resolved' => $resolved,
                ]);
            }

            if ($status === HeartbeatPingStatus::FAIL) {
                $this->openFailure($heartbeat, $data['exit_code'] ?? null, $data['message'] ?? null);

                return $recovered;
            }

            $closedFailure = $this->resolveOpen(
                $heartbeat,
                InsightType::HEARTBEAT_FAILED,
                'failure',
                'Heartbeat %s: job succeeded again (alert open for %s)',
            );

            if ($heartbeat->kind === HeartbeatKind::BACKUP && ($data['size_bytes'] ?? null) !== null) {
                $this->judgeBackupSize($heartbeat, (int) $data['size_bytes'], $ping->id);
            }

            return $recovered || $closedFailure > 0;
        });
    }

    /**
     * Compare a successful backup's size with the median of the recent ones.
     */
    private function judgeBackupSize(Heartbeat $heartbeat, int $size, int $currentPingId): void
    {
        $previous = $heartbeat->pings()
            ->where('status', HeartbeatPingStatus::SUCCESS->value)
            ->whereNotNull('size_bytes')
            ->where('id', '<', $currentPingId)
            ->orderByDesc('id')
            ->limit(self::BASELINE_RUNS)
            ->pluck('size_bytes');

        // Too little history to know what "normal" is: a verdict would be a guess.
        if ($previous->count() < self::MIN_BASELINE_RUNS) {
            return;
        }

        $median = $this->median($previous);
        $ratio = (float) config('monitoring.heartbeats.backup_size_drop_ratio', 0.5);

        if ($size >= $ratio * $median) {
            $this->resolveOpen(
                $heartbeat,
                InsightType::HEARTBEAT_FAILED,
                'size_drop',
                'Heartbeat %s: backup size back to normal (alert open for %s)',
            );

            return;
        }

        $this->open(
            $heartbeat,
            'size_drop',
            InsightSeverity::WARNING,
            sprintf(
                'Backup "%s" is abnormally small: %s against a median of %s',
                $heartbeat->name,
                $this->bytes($size),
                $this->bytes($median),
            ),
            ['size_bytes' => $size, 'median_bytes' => $median, 'exit_code' => null, 'message' => null],
            40.0,
        );
    }

    private function openFailure(Heartbeat $heartbeat, ?int $exitCode, ?string $message): void
    {
        $this->open(
            $heartbeat,
            'failure',
            InsightSeverity::CRITICAL,
            sprintf(
                'Scheduled task "%s" reported a failure%s',
                $heartbeat->name,
                $exitCode !== null ? " (exit code {$exitCode})" : '',
            ),
            ['exit_code' => $exitCode, 'message' => $message],
            80.0,
        );
    }

    /**
     * Open a HEARTBEAT_FAILED insight unless one is already open for this reason.
     *
     * @param  array<string, mixed>  $extra
     */
    private function open(
        Heartbeat $heartbeat,
        string $reason,
        InsightSeverity $severity,
        string $title,
        array $extra,
        float $impactScore,
    ): void {
        if ($this->openInsights($heartbeat, InsightType::HEARTBEAT_FAILED, $reason)->exists()) {
            return;
        }

        Insight::create([
            'team_id' => $heartbeat->team_id,
            'site' => $heartbeat->site?->primary_domain ?? 'portfolio',
            'site_id' => $heartbeat->site_id,
            'monitor_id' => null,
            'type' => InsightType::HEARTBEAT_FAILED->value,
            'severity' => $severity->value,
            'title' => $title,
            'payload' => array_merge([
                'heartbeat_id' => $heartbeat->id,
                'name' => $heartbeat->name,
                'kind' => $heartbeat->kind?->value ?? HeartbeatKind::CRON->value,
                'reason' => $reason,
            ], $extra),
            'impact_score' => $impactScore,
            'detected_at' => now(),
        ]);
    }

    /**
     * Acknowledge the open insights of a heartbeat and tell the channels that were
     * notified of the problem that it is over.
     *
     * @param  string  $recoveryFormat  sprintf format taking the heartbeat name and the alert duration
     * @return int number of insights closed
     */
    private function resolveOpen(Heartbeat $heartbeat, InsightType $type, ?string $reason, string $recoveryFormat): int
    {
        $alerts = $this->openInsights($heartbeat, $type, $reason)->lockForUpdate()->get();

        $resolvedAt = now();
        foreach ($alerts as $alert) {
            $alert->update(['acknowledged_at' => $resolvedAt]);

            if ($alert->notified_at === null) {
                continue;
            }

            $duration = AlertDuration::format($alert->detected_at ?? $resolvedAt, $resolvedAt);
            app(SeoAlertService::class)->dispatchRecovery($alert, sprintf($recoveryFormat, $heartbeat->name, $duration));
        }

        return $alerts->count();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Insight>
     */
    private function openInsights(Heartbeat $heartbeat, InsightType $type, ?string $reason)
    {
        $query = Insight::withoutGlobalScopes()
            ->where('team_id', $heartbeat->team_id)
            ->where('type', $type->value)
            ->whereNull('acknowledged_at')
            ->where('payload->heartbeat_id', $heartbeat->id);

        if ($reason !== null) {
            $query->where('payload->reason', $reason);
        }

        return $query;
    }

    /**
     * @param  Collection<int, int>  $values
     */
    private function median(Collection $values): int
    {
        $sorted = $values->map(fn ($v): int => (int) $v)->sort()->values();
        $count = $sorted->count();
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? $sorted[$middle]
            : intdiv($sorted[$middle - 1] + $sorted[$middle], 2);
    }

    private function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return round($value, 1).' '.$units[$unit];
    }
}
