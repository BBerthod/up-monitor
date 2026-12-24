<?php

namespace App\Jobs;

use App\Enums\IncidentCause;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\MonitorIncident;
use App\Services\NotificationService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Owns a down alert that could not go out at once: hidden behind a server-wide
 * outage, or relapse inside the channel cooldown. It looks again until the alert is
 * sent or the incident is over.
 */
class ReemitServerCorrelatedDownAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Unlimited looks within retryUntil(); only exceptions are counted. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 90;

    public array $backoff = [30];

    public function __construct(public int $incidentId)
    {
        $this->onQueue('monitors');
    }

    public static function schedule(int $incidentId, DateTimeInterface|int $delay): void
    {
        self::dispatch($incidentId)->delay($delay);
        self::markScheduled($incidentId, $delay);
    }

    /** False again shortly after the expected run when the job was lost. */
    public static function isScheduled(int $incidentId): bool
    {
        return Cache::has(self::scheduledKey($incidentId));
    }

    /** Also for an alert deferred to another job, like the one that ends a deploy window. */
    public static function markScheduled(int $incidentId, DateTimeInterface|int $delay): void
    {
        $runAt = $delay instanceof DateTimeInterface ? Carbon::instance($delay) : now()->addSeconds($delay);
        Cache::put(self::scheduledKey($incidentId), true, $runAt->copy()->addMinutes(5));
    }

    private static function scheduledKey(int $incidentId): string
    {
        return "notify:reemit-scheduled:{$incidentId}";
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(NotificationService $notificationService): void
    {
        Cache::forget(self::scheduledKey($this->incidentId));

        $incident = MonitorIncident::withoutGlobalScopes()->find($this->incidentId);

        if ($incident === null) {
            return;
        }

        Cache::lock("monitor:check:{$incident->monitor_id}", 60)->block(10, function () use ($incident, $notificationService): void {
            $incident->refresh();
            $monitor = $incident->monitor;

            if ($monitor === null || ! $monitor->is_active || $incident->resolved_at !== null
                || ! $notificationService->isDownAlertOwed($monitor, $incident)) {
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
                    // Look again: this site may stay down once the others are back.
                    $delay = max(60, (int) config('monitoring.server_correlation_window_seconds', 120));
                    self::markScheduled($incident->id, $delay);
                    $this->release($delay);

                    return;
                }
            }

            $notificationService->notifyDown(
                $monitor,
                $incident,
                $monitor->checks()->latest('checked_at')->first(),
                skipServerCorrelationWindow: true,
                onlyOwedChannels: true,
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
