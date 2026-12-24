<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\SeoDailyCollector;
use Illuminate\Console\Command;

class CollectSeoDailyCommand extends Command
{
    protected $signature = 'seo:collect-daily
                            {--site= : Site ID (every active site when omitted)}
                            {--days= : Force the Google window, in days back from today}';

    protected $description = 'Collect the daily Search Console and Bing series; a manual catch-up of the scheduled run.';

    public function handle(SeoDailyCollector $collector): int
    {
        $days = $this->option('days');

        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 3)) {
            $this->error('--days must be an integer of at least 3.');

            return self::FAILURE;
        }

        $sites = Site::withoutGlobalScopes()
            ->when($this->option('site') !== null, fn ($q) => $q->whereKey((int) $this->option('site')), fn ($q) => $q->active())
            ->orderBy('id')
            ->get();

        if ($sites->isEmpty()) {
            $this->error('No site to collect.');

            return self::FAILURE;
        }

        foreach ($sites as $site) {
            $result = $collector->collect($site, $days !== null ? (int) $days : null);

            $this->line("site {$site->id}: google {$result['google']} days, bing {$result['bing']} days");
        }

        return self::SUCCESS;
    }
}
