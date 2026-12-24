<?php

namespace App\Console\Commands;

use App\Services\Ingest\IngestIssueBackfiller;
use Illuminate\Console\Command;

class BackfillIngestIssuesCommand extends Command
{
    protected $signature = 'ingest:backfill-issues {--batch=1000 : Events processed per batch}';

    protected $description = 'Group ingest events stored before issues existed into issues (idempotent).';

    public function handle(IngestIssueBackfiller $backfiller): int
    {
        $batch = max(1, (int) $this->option('batch'));

        $result = $backfiller->run($batch, function (int $events, int $issues): void {
            $this->line("  {$events} events attached, {$issues} issues touched");
        });

        $this->info("Done: {$result['events']} events attached to {$result['issues']} issues.");

        return self::SUCCESS;
    }
}
