<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Keywords\KeywordMetricsRefresher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class RefreshKeywordMetricsCommand extends Command
{
    protected $signature = 'keywords:refresh-metrics
        {--site= : Only the keywords of this site ID}
        {--force : Refresh keywords already refreshed this month}
        {--dry-run : List the tasks and their highest cost without sending anything}';

    protected $description = 'Refresh the monthly search volume and difficulty of active tracked keywords.';

    public function handle(KeywordMetricsRefresher $refresher, DataForSeoClient $client): int
    {
        if (! $this->option('dry-run') && ! $client->isConfigured()) {
            $this->warn('DataForSEO is not configured; nothing sent.');

            return self::SUCCESS;
        }

        $teams = Site::withoutGlobalScopes()->active()
            ->when($this->option('site'), fn ($query, $id) => $query->whereKey((int) $id))
            ->pluck('team_id', 'id');
        if ($this->option('site') && $teams->isEmpty()) {
            $this->error('No active site with this ID.');

            return self::FAILURE;
        }

        foreach ($teams->unique()->sort()->values() as $teamId) {
            $siteIds = $teams->filter(fn ($team) => $team === $teamId)->keys()->all();
            $keywords = $this->dueKeywords($siteIds)->get(['id', 'site_id', 'keyword', 'location_code', 'language_code']);
            foreach ($refresher->batches($keywords) as $batch) {
                $label = sprintf('team %d, location %d/%s: %d keywords', $teamId, $batch->first()->location_code, $batch->first()->language_code, $batch->count());
                if ($this->option('dry-run')) {
                    $this->line(sprintf('%s, at most $%.4f', $label, $refresher->estimateUsd($batch)));

                    continue;
                }
                try {
                    $done = $refresher->refresh($teamId, $batch);
                } catch (DataForSeoBudgetExceeded) {
                    $this->warn("{$label}: monthly research budget reached, remaining keywords of team {$teamId} skipped");

                    break;
                }
                $this->line(sprintf('%s, volume %s, difficulty %s', $label,
                    $done['search_volume'] ? 'ok' : 'not refreshed', $done['keyword_difficulty'] ? 'ok' : 'not refreshed'));
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $siteIds
     * @return Builder<TrackedKeyword>
     */
    private function dueKeywords(array $siteIds): Builder
    {
        return TrackedKeyword::query()->whereIn('site_id', $siteIds)->where('active', true)
            ->unless($this->option('force'), fn (Builder $query) => $query->where(fn (Builder $due) => $due
                ->whereNull('metrics_checked_at')->orWhere('metrics_checked_at', '<', now()->utc()->startOfMonth())))
            ->orderBy('location_code')->orderBy('language_code')->orderBy('id');
    }
}
