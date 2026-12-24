<?php

namespace App\Jobs;

use App\Enums\CheckStatus;
use App\Events\MonitorChecked;
use App\Models\Monitor;
use App\Services\CheckService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunCheck implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [5, 15];

    public int $timeout = 45;

    /**
     * Drop duplicate pending jobs for the same monitor. 60s matches the
     * minimum check interval and sits just above $timeout.
     */
    public int $uniqueFor = 60;

    /**
     * @param  int  $confirmationAttempt  Re-checks already run for a failure the
     *                                    monitor saw while it had no open incident (0 = scheduled check).
     */
    public function __construct(public Monitor $monitor, public int $confirmationAttempt = 0)
    {
        $this->onQueue('monitors');
    }

    public function uniqueId(): string
    {
        // A re-check is dispatched while the scheduled check still holds the
        // monitor's unique lock: it needs its own key or it would be dropped.
        return $this->confirmationAttempt === 0
            ? (string) $this->monitor->id
            : "{$this->monitor->id}:confirm:{$this->confirmationAttempt}";
    }

    public function handle(CheckService $checkService): void
    {
        // The monitor may have been paused while a re-check was waiting.
        if ($this->confirmationAttempt > 0 && ! $this->monitor->is_active) {
            return;
        }

        $result = $checkService->probe($this->monitor);

        // A failure seen while the monitor is up is re-checked before it opens
        // an incident. The re-check is a delayed job rather than a sleep, so the
        // two monitors workers (shared with notifications) stay free meanwhile.
        if ($checkService->shouldConfirmFailure($this->monitor, $result, $this->confirmationAttempt)) {
            $delaySeconds = max(0, (int) config('monitoring.availability_confirmation.delay_seconds', 10));

            Log::info('RunCheck: availability failure, re-checking before opening an incident', [
                'monitor_id' => $this->monitor->id,
                'attempt' => $this->confirmationAttempt + 1,
                'delay_seconds' => $delaySeconds,
                'cause' => $result->cause?->value,
                'status_code' => $result->statusCode,
                'response_time_ms' => $result->responseTimeMs,
                // Query strings already stripped, unlike errorMessage.
                'network_error' => $result->networkErrorDetail,
            ]);

            // Keeps DispatchChecks from scheduling another check of this monitor meanwhile.
            $this->monitor->update(['last_checked_at' => now()]);

            self::dispatch($this->monitor, $this->confirmationAttempt + 1)->delay($delaySeconds);

            return;
        }

        if ($this->confirmationAttempt > 0 && $result->status === CheckStatus::UP) {
            Log::info('RunCheck: availability failure not confirmed, monitor recorded up', [
                'monitor_id' => $this->monitor->id,
                'attempt' => $this->confirmationAttempt,
            ]);
        }

        $check = $checkService->record($this->monitor, $result);

        MonitorChecked::dispatch($this->monitor, $check);
    }

    public function failed(Throwable $e): void
    {
        Log::error('RunCheck job failed', [
            'monitor_id' => $this->monitor->id,
            'error' => $e->getMessage(),
        ]);
    }
}
