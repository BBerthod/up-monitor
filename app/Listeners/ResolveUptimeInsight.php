<?php

namespace App\Listeners;

use App\Events\IncidentResolved;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Support\UptimeInsightGroup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Auto-resolves the inbox projection of an uptime incident: when the incident is
 * resolved, the matching unacknowledged UPTIME_INCIDENT insight is acknowledged
 * (the same mechanism server-health auto-resolution uses). An insight shared by
 * several monitors closes with the last of them.
 *
 * Queued on `monitors`, so it never breaks the recovery path. Exceptions are left to
 * the queue, which retries: a swallowed lock timeout would leave the insight open.
 */
class ResolveUptimeInsight implements ShouldQueue
{
    public string $queue = 'monitors';

    public int $tries = 3;

    public array $backoff = [30, 60];

    public function handle(IncidentResolved $event): void
    {
        // Functional-check incidents now get a mirrored UPTIME_INCIDENT insight too
        // (see CreateUptimeInsight) — resolve it the same way, or it would sit open on
        // the Vikunja board forever after the check recovers.
        self::acknowledgeIfMonitorHasNoOpenIncidents($event->incident->monitor_id);
    }

    public function failed(IncidentResolved $event, Throwable $e): void
    {
        Log::error('ResolveUptimeInsight: failed to auto-resolve inbox insight', [
            'incident_id' => $event->incident->id,
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * Close the open UPTIME_INCIDENT insights naming this monitor, only when no
     * incident (availability or functional) of any monitor they name remains open.
     *
     * Called from the listener and from monitor/incident purge paths so a
     * deleted incident does not leave the inbox projection hanging — and so
     * resolving one of two overlapping incidents does not hide the other.
     */
    public static function acknowledgeIfMonitorHasNoOpenIncidents(?int $monitorId): void
    {
        $teamId = $monitorId === null
            ? null
            : Monitor::withoutGlobalScopes()->whereKey($monitorId)->value('team_id');

        if ($teamId === null) {
            return;
        }

        // Every open one, not just the latest: two concurrent CreateUptimeInsight runs
        // could once mirror the same incident twice, and closing only one left the twin
        // open forever (14/12: three duplicates).
        UptimeInsightGroup::locked($teamId, fn () => UptimeInsightGroup::openNaming($monitorId)
            ->get()
            ->filter(fn (Insight $insight): bool => self::isOver($insight))
            ->each->acknowledge());
    }

    /**
     * Whether none of the monitors this insight names has an open incident left. A
     * deleted monitor took its incidents with it, so it no longer holds the insight.
     */
    public static function isOver(Insight $insight): bool
    {
        $monitorIds = UptimeInsightGroup::monitorIds($insight);

        if ($monitorIds === []) {
            return false;
        }

        $open = MonitorIncident::withoutGlobalScopes()
            ->whereIn('monitor_id', $monitorIds)
            ->whereNull('resolved_at')
            ->get(['id', 'monitor_id', 'functional_check_id']);

        if (UptimeInsightGroup::incidents($insight) === [] || $open->contains('functional_check_id', null)) {
            return $open->isEmpty();
        }

        // Only functional incidents are left. One that has its own insight must not hold
        // the outage's: a sitemap check failing for weeks would keep 40 sites "DOWN".
        $functional = UptimeInsightGroup::query()
            ->whereIn('monitor_id', $open->pluck('monitor_id'))
            ->whereNotNull('payload->functional_check_id')
            ->where(fn (Builder $q) => $q
                ->whereNull('acknowledged_at')
                ->orWhereIn('payload->incident_id', $open->modelKeys()))
            ->get(['monitor_id', 'payload', 'acknowledged_at']);

        return $open->every(fn (MonitorIncident $incident): bool => $functional->contains(
            fn (Insight $own): bool => $own->monitor_id === $incident->monitor_id
                && ($own->acknowledged_at === null || $own->payload['incident_id'] === $incident->id),
        ));
    }
}
