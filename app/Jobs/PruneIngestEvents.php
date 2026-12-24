<?php

namespace App\Jobs;

use App\Enums\IngestIssueStatus;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneIngestEvents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function handle(): void
    {
        $retentionDays = (int) config('monitoring.ingest_events_retention_days', 30);
        $cutoff = now()->subDays($retentionDays);
        $total = 0;

        do {
            $deleted = IngestEvent::where('occurred_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $total += $deleted;
        } while ($deleted > 0);

        if ($total > 0) {
            Log::info('PruneIngestEvents: deleted old ingest events', [
                'count' => $total,
                'retention_days' => $retentionDays,
            ]);
        }

        // Ignored issues are kept: deleting them would let the noise come back.
        $issuesTotal = 0;

        do {
            $deleted = IngestIssue::where('status', '!=', IngestIssueStatus::IGNORED->value)
                ->where('last_seen_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $issuesTotal += $deleted;
        } while ($deleted > 0);

        if ($issuesTotal > 0) {
            Log::info('PruneIngestEvents: deleted old ingest issues', [
                'count' => $issuesTotal,
                'retention_days' => $retentionDays,
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('PruneIngestEvents job failed', [
            'error' => $e->getMessage(),
        ]);
    }
}
