<?php

namespace App\Jobs;

use App\Enums\IngestIssueStatus;
use App\Models\IngestIssue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ResolveStaleIngestIssues implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function handle(): void
    {
        $days = (int) config('monitoring.ingest_issue_auto_resolve_days', 7);

        $resolved = IngestIssue::query()
            ->where('status', IngestIssueStatus::OPEN->value)
            ->where('last_seen_at', '<', now()->subDays($days))
            ->update([
                'status' => IngestIssueStatus::RESOLVED->value,
                'resolved_at' => now(),
            ]);

        if ($resolved > 0) {
            Log::info('ResolveStaleIngestIssues: resolved quiet ingest issues', [
                'count' => $resolved,
                'quiet_days' => $days,
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('ResolveStaleIngestIssues job failed', [
            'error' => $e->getMessage(),
        ]);
    }
}
