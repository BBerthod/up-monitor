<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Keywords\GscKeywordSeeder;
use Illuminate\Console\Command;

class SeedKeywordsFromGscCommand extends Command
{
    protected $signature = 'keywords:seed-from-gsc {--site= : Site ID} {--dry-run : Preview without writing} {--explain : Also list skipped queries with their reason}';

    protected $description = 'Seed active sites with their top Search Console queries.';

    public function handle(GscKeywordSeeder $seeder): int
    {
        $siteId = $this->option('site');

        if ($siteId !== null && ! ctype_digit((string) $siteId)) {
            $this->error('--site must be a site ID.');

            return self::FAILURE;
        }

        $sites = Site::query()->where('is_active', true)
            ->when($siteId !== null, fn ($query) => $query->whereKey((int) $siteId));

        foreach ($sites->lazyById() as $site) {
            $result = $seeder->run($site, (bool) $this->option('dry-run'));

            foreach ($result['created'] as $keyword) {
                $this->line("{$site->id}\t{$keyword['market']}\t{$keyword['keyword']}");
            }

            if ($this->option('explain')) {
                foreach ($result['skipped'] as $skipped) {
                    $this->line("{$site->id}\tskipped\t{$skipped['reason']}\t{$skipped['query']}");
                }
            }
        }

        return self::SUCCESS;
    }
}
