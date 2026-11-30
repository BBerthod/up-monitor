<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Keywords\KeywordIntentClusterer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ClusterKeywordsCommand extends Command
{
    protected $signature = 'keywords:cluster {--site= : Site ID} {--dry-run : Preview without writing}';

    protected $description = 'Pause tracked keywords that share an intent with a better keyword of the same site and market.';

    public function handle(KeywordIntentClusterer $clusterer): int
    {
        $siteId = $this->option('site');
        if ($siteId !== null && ! ctype_digit((string) $siteId)) {
            $this->error('--site must be a site ID.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $sites = $siteId !== null
            ? Site::query()->whereKey((int) $siteId)
            : Site::query()->where('is_active', true)->whereHas('trackedKeywords', fn ($query) => $query->where('active', true));

        foreach ($sites->lazyById() as $site) {
            $counts = $dryRun
                ? $this->report($site, $clusterer->clusters($site), true)
                : DB::transaction(function () use ($site, $clusterer): array {
                    TrackedKeyword::query()->where('site_id', $site->id)->lockForUpdate()->pluck('id');

                    return $this->report($site, $clusterer->clusters($site), false);
                });

            $paused = $dryRun ? 'would-pause' : 'paused';
            $this->line("{$site->id}: {$counts['groups']} groups, {$counts['paused']} {$paused}, {$counts['protected']} protected");
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{market: string, pivot: TrackedKeyword, members: list<array{keyword: TrackedKeyword, reason: string, shared: int}>}>  $clusters
     * @return array{groups: int, paused: int, protected: int}
     */
    private function report(Site $site, array $clusters, bool $dryRun): array
    {
        $counts = ['groups' => count($clusters), 'paused' => 0, 'protected' => 0];
        $now = now();

        foreach ($clusters as $cluster) {
            $pivot = $cluster['pivot'];
            foreach ($cluster['members'] as $member) {
                $keyword = $member['keyword'];
                // A hand-locked tier is never rewritten, like KeywordTierPlanner guarantees.
                if ($keyword->is_target || $keyword->tier_locked) {
                    $action = 'protected';
                    $counts['protected']++;
                } else {
                    $action = $dryRun ? 'would-pause' : 'paused';
                    $counts['paused']++;
                    if (! $dryRun) {
                        $keyword->update(['tier' => 'paused', 'tier_changed_at' => $now]);
                    }
                }

                $this->line("{$site->id}\t{$cluster['market']}\t{$pivot->id}\t{$pivot->keyword}\t{$keyword->id}\t{$keyword->keyword}\t{$member['reason']}\t{$member['shared']}\t{$action}");
            }
        }

        return $counts;
    }
}
