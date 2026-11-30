<?php

namespace App\Listeners;

use App\Enums\InsightType;
use App\Events\IncidentResolved;
use App\Models\Insight;
use App\Models\MonitorIncident;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Auto-resolves the inbox projection of an uptime incident: when the incident is
 * resolved, the matching unacknowledged UPTIME_INCIDENT insight is acknowledged
 * (the same mechanism server-health auto-resolution uses).
 *
 * Queued on `monitors`, try/catch-guarded so it never breaks the recovery path.
 */
class ResolveUptimeInsight implements ShouldQueue
{
    public string $queue = 'monitors';

    public int $tries = 3;

    public array $backoff = [30, 60];

    public function handle(IncidentResolved $event): void
    {
        $incident = $event->incident;

        // Functional-check incidents now get a mirrored UPTIME_INCIDENT insight too
        // (see CreateUptimeInsight) — resolve it the same way, or it would sit open on
        // the Vikunja board forever after the check recovers.
        try {
            self::acknowledgeIfMonitorHasNoOpenIncidents($incident->monitor_id);
        } catch (Throwable $e) {
            Log::error('ResolveUptimeInsight: failed to auto-resolve inbox insight', [
                'incident_id' => $incident->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Close the open UPTIME_INCIDENT insight for this monitor only when no
     * incident (availability or functional) remains open.
     *
     * Called from the listener and from monitor/incident purge paths so a
     * deleted incident does not leave the inbox projection hanging — and so
     * resolving one of two overlapping incidents does not hide the other.
     */
    public static function acknowledgeIfMonitorHasNoOpenIncidents(?int $monitorId): void
    {
        if ($monitorId === null) {
            return;
        }

        $hasOpenIncident = MonitorIncident::withoutGlobalScopes()
            ->where('monitor_id', $monitorId)
            ->whereNull('resolved_at')
            ->exists();

        if ($hasOpenIncident) {
            return;
        }

        $insight = Insight::withoutGlobalScopes()
            ->where('monitor_id', $monitorId)
            ->where('type', InsightType::UPTIME_INCIDENT->value)
            ->whereNull('acknowledged_at')
            ->orderByDesc('detected_at')
            ->first();

        $insight?->acknowledge();
    }
}
