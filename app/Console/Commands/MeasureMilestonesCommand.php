<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MilestoneImpactService;
use Illuminate\Console\Command;

class MeasureMilestonesCommand extends Command
{
    protected $signature = 'milestones:measure
                            {--site= : Site ID (every site when omitted)}';

    protected $description = 'Measure the before/after effect of every confirmed milestone from the daily search series.';

    public function handle(MilestoneImpactService $impact): int
    {
        $site = $this->option('site');

        if ($site !== null && ! ctype_digit((string) $site)) {
            $this->error('--site must be a site ID.');

            return self::FAILURE;
        }

        $measured = $impact->refreshAll($site !== null ? (int) $site : null);

        $this->info("Measured {$measured} milestone(s).");

        return self::SUCCESS;
    }
}
