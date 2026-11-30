<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Keywords\KeywordRevenueAttributor;
use App\Services\Seo\PageRevenueCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackfillPageRevenue extends Command
{
    protected $signature = 'seo:backfill-page-revenue {--site= : Site ID} {--days=90 : Complete days to read}';

    protected $description = 'Backfill daily GA4 landing page revenue and attribute it to keywords.';

    public function handle(PageRevenueCollector $collector, KeywordRevenueAttributor $attributor): int
    {
        $days = (string) $this->option('days');
        $siteId = $this->option('site');
        if (! ctype_digit($days) || (int) $days < 1 || (int) $days > 400
            || ($siteId !== null && (! ctype_digit((string) $siteId) || (int) $siteId < 1))) {
            $this->error('Use --days between 1 and 400 and a positive --site ID.');

            return self::FAILURE;
        }

        $sites = Site::withoutGlobalScopes()
            ->when($siteId !== null, fn ($query) => $query->whereKey((int) $siteId), fn ($query) => $query->active())
            ->orderBy('id')->get();
        if ($sites->isEmpty()) {
            $this->error('No site to collect.');

            return self::FAILURE;
        }

        $status = self::SUCCESS;
        foreach ($sites as $site) {
            try {
                $written = $collector->collect($site, now()->subDays((int) $days)->startOfDay(), now()->subDay()->startOfDay());
                $attributor->attribute($site);
                $this->line("site {$site->id}: {$written} page/day rows");
            } catch (Throwable $e) {
                Log::warning('Page revenue backfill failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);
                $this->error("site {$site->id}: collection failed");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
