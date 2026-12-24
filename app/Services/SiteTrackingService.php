<?php

namespace App\Services;

use App\Enums\SiteTrackingStatus;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Site;
use App\Support\UptimeInsightGroup;
use Illuminate\Support\Facades\DB;

/**
 * Puts a site aside (paused / dropped) or brings it back, without deleting it.
 *
 * Collection, detectors, alerts and reports skip every site that is not
 * "tracked" through Site::active(); this service handles what that scope
 * cannot: the site's monitors and heartbeats (paused with the regular
 * `is_active` flag, which is what stops the checks) and the insights already
 * open on it.
 */
class SiteTrackingService
{
    public function change(Site $site, SiteTrackingStatus $status, ?string $reason = null): void
    {
        $current = $site->tracking_status ?? SiteTrackingStatus::TRACKED;

        if ($current === $status) {
            return;
        }

        DB::transaction(function () use ($site, $current, $status, $reason): void {
            if ($current === SiteTrackingStatus::TRACKED) {
                $this->pauseMonitors($site);
                $this->pauseHeartbeats($site);
                $this->acknowledgeOpenInsights($site);
            } elseif ($status === SiteTrackingStatus::TRACKED) {
                $this->resumeMonitors($site);
                $this->resumeHeartbeats($site);
            }

            $site->update([
                'tracking_status' => $status,
                // The reason only describes a set-aside status: a site that is
                // tracked again carries none, whatever the form sent back.
                'tracking_reason' => $status === SiteTrackingStatus::TRACKED ? null : $reason,
                'tracking_changed_at' => now(),
            ]);
        });
    }

    /**
     * Apply the tracking fields of a validated site payload. A reason sent
     * without a status is ignored: the reason only describes a status change.
     *
     * @param  array<string, mixed>  $validated
     */
    public function changeFromInput(Site $site, array $validated): void
    {
        $status = $validated['tracking_status'] ?? null;

        if ($status === null) {
            return;
        }

        $this->change($site, SiteTrackingStatus::from($status), $validated['tracking_reason'] ?? null);
    }

    /**
     * Same flag as POST /api/monitors/{id}/pause (`is_active = false`), plus the
     * marker that lets the way back resume only these monitors.
     */
    private function pauseMonitors(Site $site): void
    {
        $this->monitorsOf($site)
            ->where('is_active', true)
            ->update(['is_active' => false, 'paused_by_site_tracking' => true]);
    }

    private function resumeMonitors(Site $site): void
    {
        $this->monitorsOf($site)
            ->where('paused_by_site_tracking', true)
            ->update(['is_active' => true, 'paused_by_site_tracking' => false]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Monitor> */
    private function monitorsOf(Site $site)
    {
        return Monitor::withoutGlobalScopes()->where('site_id', $site->id);
    }

    /**
     * `heartbeats:check` only sweeps active heartbeats, so `is_active = false`
     * silences it, never-pinged ones included.
     */
    private function pauseHeartbeats(Site $site): void
    {
        $this->heartbeatsOf($site)
            ->where('is_active', true)
            ->update(['is_active' => false, 'paused_by_site_tracking' => true]);
    }

    private function resumeHeartbeats(Site $site): void
    {
        $this->heartbeatsOf($site)
            ->where('paused_by_site_tracking', true)
            ->update(['is_active' => true, 'paused_by_site_tracking' => false]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Heartbeat> */
    private function heartbeatsOf(Site $site)
    {
        return Heartbeat::withoutGlobalScopes()->where('site_id', $site->id);
    }

    /**
     * Row by row on purpose: the Insight model events bust the triage badge
     * cache and broadcast the acknowledgement, which a mass update would skip.
     * An outage shared with another site that is still down stays open for that site.
     */
    private function acknowledgeOpenInsights(Site $site): void
    {
        Insight::withoutGlobalScopes()
            ->where('site_id', $site->id)
            ->whereNull('acknowledged_at')
            ->get()
            ->reject(fn (Insight $insight): bool => UptimeInsightGroup::incidents($insight) !== []
                && MonitorIncident::withoutGlobalScopes()
                    ->whereIn('monitor_id', UptimeInsightGroup::monitorIds($insight))
                    ->whereNotIn('monitor_id', $this->monitorsOf($site)->select('id'))
                    ->whereNull('resolved_at')
                    ->exists())
            ->each(fn (Insight $insight) => $insight->update(['acknowledged_at' => now()]));
    }
}
