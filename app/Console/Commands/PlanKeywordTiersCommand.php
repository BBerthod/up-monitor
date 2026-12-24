<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Keywords\KeywordTierPlanner;
use Illuminate\Console\Command;

class PlanKeywordTiersCommand extends Command
{
    protected $signature = 'keywords:plan {--site= : Site ID}';

    protected $description = 'Plan keyword check tiers for active sites.';

    public function handle(KeywordTierPlanner $planner): int
    {
        $siteId = $this->option('site');
        if ($siteId !== null && ! ctype_digit((string) $siteId)) {
            $this->error('--site must be a site ID.');

            return self::FAILURE;
        }

        $sites = Site::query()->where('is_active', true)
            ->when($siteId !== null, fn ($query) => $query->whereKey((int) $siteId));
        foreach ($sites->lazyById() as $site) {
            $counts = $planner->plan($site);
            $this->line("{$site->id}: {$counts['daily']} daily, {$counts['weekly']} weekly, {$counts['monthly']} monthly; {$counts['changes']} changes");
        }

        return self::SUCCESS;
    }
}
