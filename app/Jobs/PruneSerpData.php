<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneSerpData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function handle(): void
    {
        $now = now('UTC');
        $resultsCutoff = $now->copy()->subDays((int) config('monitoring.keyword_serp.retention_days.serp_results', 180));
        $snapshotsCutoff = $now->copy()->subDays((int) config('monitoring.keyword_serp.retention_days.serp_snapshots', 400));
        $tasksCutoff = $now->copy()->subDays((int) config('monitoring.keyword_serp.retention_days.serp_tasks', 400));
        $dailyCutoff = $now->copy()->subDays((int) config('monitoring.keyword_serp.retention_days.tracked_keyword_daily', 400))->toDateString();

        $expiredResultSnapshots = DB::table('serp_snapshots')->select('id')->where('checked_at', '<', $resultsCutoff);

        $queries = [
            'serp_results' => DB::table('serp_results')->whereIn('serp_snapshot_id', $expiredResultSnapshots),
            'serp_snapshots' => DB::table('serp_snapshots')->where('checked_at', '<', $snapshotsCutoff),
            'serp_tasks' => DB::table('serp_tasks')->where('posted_at', '<', $tasksCutoff),
            'tracked_keyword_daily' => DB::table('tracked_keyword_daily')->where('day', '<', $dailyCutoff),
        ];

        foreach ($queries as $table => $query) {
            $total = $this->prune($query);

            if ($total > 0) {
                Log::info('PruneSerpData: deleted expired rows', [
                    'table' => $table,
                    'count' => $total,
                ]);
            }
        }
    }

    private function prune(Builder $query): int
    {
        $total = 0;

        // Selecting IDs first bounds DELETE batches on PostgreSQL as well as MySQL.
        do {
            $ids = (clone $query)->orderBy('id')->limit(1000)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = (clone $query)->whereIn('id', $ids)->delete();
            $total += $deleted;
        } while ($deleted > 0);

        return $total;
    }

    public function failed(Throwable $e): void
    {
        Log::error('PruneSerpData job failed', [
            'error' => $e->getMessage(),
        ]);
    }
}
