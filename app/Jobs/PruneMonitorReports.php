<?php

namespace App\Jobs;

use App\Models\MonitorReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneMonitorReports implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function handle(): void
    {
        $retentionDays = (int) config('monitoring.monitor_reports.retention_days', 400);

        // A zero or negative retention would wipe the whole history: refuse.
        if ($retentionDays < 1) {
            Log::warning('PruneMonitorReports: retention below 1 day, nothing deleted', [
                'retention_days' => $retentionDays,
            ]);

            return;
        }

        $cutoff = now()->subDays($retentionDays);
        $total = 0;

        do {
            // No auth in queue context: the team scope is skipped, all teams are pruned.
            $deleted = MonitorReport::where('run_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $total += $deleted;
        } while ($deleted > 0);

        if ($total > 0) {
            Log::info('PruneMonitorReports: deleted old monitor reports', [
                'count' => $total,
                'retention_days' => $retentionDays,
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('PruneMonitorReports job failed', [
            'error' => $e->getMessage(),
        ]);
    }
}
