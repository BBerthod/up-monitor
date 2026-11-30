<?php

namespace App\Jobs;

use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\MonitorIncident;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReemitServerCorrelatedDownAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 90;

    public array $backoff = [30];

    public function __construct(public int $incidentId)
    {
        $this->onQueue('monitors');
    }

    public function handle(NotificationService $notificationService): void
    {
        $incident = MonitorIncident::withoutGlobalScopes()->find($this->incidentId);

        if ($incident === null) {
            return;
        }

        Cache::lock("monitor:check:{$incident->monitor_id}", 60)->block(10, function () use ($incident, $notificationService): void {
            $incident->refresh();
            $monitor = $incident->monitor;

            if ($monitor === null || ! $monitor->is_active || $incident->resolved_at !== null || $incident->down_notified_at !== null) {
                return;
            }

            $serverId = $monitor->site?->server_id;
            if ($serverId !== null) {
                $openIncidentCount = MonitorIncident::withoutGlobalScopes()
                    ->availability()
                    ->whereNull('resolved_at')
                    ->where('cause', '!=', IncidentCause::TIMEOUT->value)
                    ->whereHas('monitor', fn ($query) => $query
                        ->where('is_active', true)
                        ->whereHas('site', fn ($query) => $query->where('server_id', $serverId)))
                    ->count();
                $isServerOutage = $openIncidentCount >= (int) config('monitoring.server_correlation_storm_threshold', 3);
                $serverAlertSent = Cache::has("server_down_corr_sent:{$serverId}")
                    || Insight::withoutGlobalScopes()
                        ->where('type', InsightType::SERVER_HEALTH->value)
                        ->whereNull('acknowledged_at')
                        ->whereNotNull('notified_at')
                        ->where('payload->server_id', $serverId)
                        ->where('payload->metric', 'heartbeat')
                        ->exists();
                $suppress = $isServerOutage && $serverAlertSent;

                Log::info(
                    $suppress
                        ? 'ReemitServerCorrelatedDownAlert: suppressed — server-wide outage'
                        : 'ReemitServerCorrelatedDownAlert: retrying — no covered server-wide outage',
                    [
                        'server_id' => $serverId,
                        'open_incident_count' => $openIncidentCount,
                    ],
                );

                if ($suppress) {
                    return;
                }
            }

            $notificationService->notifyDown(
                $monitor,
                $incident,
                $monitor->checks()->latest('checked_at')->first(),
                skipServerCorrelationWindow: true,
            );
        });
    }

    public function failed(Throwable $e): void
    {
        Log::error('ReemitServerCorrelatedDownAlert: failed', [
            'incident_id' => $this->incidentId,
            'error' => $e->getMessage(),
        ]);
    }
}
