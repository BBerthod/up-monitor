<?php

namespace App\Jobs;

use App\Models\Team;
use App\Services\Tascinx\TascinxClient;
use App\Services\Tascinx\TascinxTaskService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the Tascinx board in step with Up's insights — the successor of
 * SyncVikunjaTasks, with the same three phases in the same order, per team:
 *
 *   observe    → refresh the link table from live insights (sets first_seen_at)
 *   promote    → create cards for problems that have persisted long enough
 *   reconcile  → move cards whose problem is gone to done, acknowledge insights
 *                whose card a human has finished
 *
 * A rate limit from Tascinx stops every remote call for the rest of the run
 * (the service holds the flag); observation, which is local, still runs for
 * every team so no problem looks resolved just because the board was busy.
 */
class SyncTascinxTasks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public array $backoff = [60];

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue('monitors');
    }

    public function handle(TascinxTaskService $service, TascinxClient $client): void
    {
        if (! $client->isConfigured()) {
            Log::debug('SyncTascinxTasks: not configured, skipping');

            return;
        }

        $totals = ['observed' => 0, 'promoted' => 0, 'closed' => 0, 'acknowledged' => 0];

        foreach (Team::query()->cursor() as $team) {
            // Enabling is per team: a team that switched the integration off is skipped.
            if (! $service->isEnabledFor($team)) {
                continue;
            }

            try {
                $totals['observed'] += $service->observe($team);
                $totals['promoted'] += $service->promote($team);

                $reconciled = $service->reconcile($team);
                $totals['closed'] += $reconciled['closed'];
                $totals['acknowledged'] += $reconciled['acknowledged'];
            } catch (Throwable $e) {
                Log::error('SyncTascinxTasks: team sweep failed', [
                    'team_id' => $team->id,
                    'error' => $e->getMessage(),
                ]);
                // Continue — one team's board must not block another's.
            }
        }

        if ($service->isRateLimited()) {
            Log::warning('SyncTascinxTasks: rate limited by Tascinx, remote calls resume next sweep');
        }

        // Only log when something actually happened: a quiet sweep every fifteen
        // minutes would drown the log it is supposed to make readable.
        if (array_sum($totals) > 0) {
            Log::info('SyncTascinxTasks: sweep complete', $totals);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('SyncTascinxTasks job failed', [
            'job' => static::class,
            'error' => $e->getMessage(),
        ]);
    }
}
