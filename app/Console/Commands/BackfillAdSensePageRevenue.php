<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\AdSenseCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackfillAdSensePageRevenue extends Command
{
    protected $signature = 'adsense:backfill-page-revenue {--site= : Site ID} {--days=30 : Complete days to read}';

    protected $description = 'Backfill eligible AdSense page revenue within the last 30 complete days.';

    public function handle(AdSenseCollector $collector): int
    {
        $days = (string) $this->option('days');
        $siteId = $this->option('site');
        if (! ctype_digit($days) || (int) $days < 1 || (int) $days > 30
            || ($siteId !== null && (! ctype_digit((string) $siteId) || (int) $siteId < 1))) {
            $this->error('Use --days between 1 and 30 and a positive --site ID.');

            return self::FAILURE;
        }

        $sites = Site::withoutGlobalScopes()
            ->when($siteId !== null, fn ($query) => $query->whereKey((int) $siteId), fn ($query) => $query->active())
            ->orderBy('id')->get();
        if ($sites->isEmpty()) {
            $this->error('No site to collect.');

            return self::FAILURE;
        }

        $from = now()->subDays((int) $days)->startOfDay()->toImmutable();
        $to = now()->subDay()->startOfDay()->toImmutable();
        $status = self::SUCCESS;
        foreach ($sites as $site) {
            try {
                $written = $collector->collectPageRevenue($site, $from, $to);
                if ($written === null) {
                    $this->error("site {$site->id}: report unavailable");
                    $status = self::FAILURE;

                    continue;
                }
                $this->line("site {$site->id}: {$written} page/day rows");
            } catch (Throwable $e) {
                Log::warning('AdSense page revenue backfill failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);
                $this->error("site {$site->id}: collection failed");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
