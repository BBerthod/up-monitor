<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Seo\TrackedPages;
use App\Services\SeoDailyCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CollectUrlIndexStates implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(TrackedPages $pages, SeoDailyCollector $seoDailyCollector): void
    {
        Site::withoutGlobalScopes()->where('is_active', true)
            ->whereNotNull('gsc_property')->where('gsc_property', '!=', '')
            ->whereHas('trackedKeywords', fn ($query) => $query->where('active', true)->where('tier', '!=', 'paused'))
            ->eachById(function (Site $site) use ($pages, $seoDailyCollector): void {
                try {
                    if ($seoDailyCollector->gscProperty($site) === null || $pages->forSite($site)->isEmpty()) {
                        return;
                    }
                    CollectUrlIndexStatesForSite::dispatch($site);
                } catch (Throwable $e) {
                    Log::warning('CollectUrlIndexStates: site dispatch failed', [
                        'site_id' => $site->id, 'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
