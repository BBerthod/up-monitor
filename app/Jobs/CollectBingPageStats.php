<?php

namespace App\Jobs;

use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bing's per-page figures: one GetPageStats call per site with a Bing property,
 * once a week. Runs every day and takes the sites whose id falls on today
 * (id % 7 = day of week), so the ~25 weekly calls spread over seven days, about
 * four a day, instead of adding 25 calls to one day on a Bing account that is
 * shared with other tools and refused beyond about 50 calls a day. Within a day
 * the sites are spaced by monitoring.bing_page_stats.spacing_minutes.
 */
class CollectBingPageStats implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(): void
    {
        if (empty(config('services.bing.api_key'))) {
            return;
        }

        $spacing = max(0, (int) config('monitoring.bing_page_stats.spacing_minutes', 10));
        $position = 0;

        Site::withoutGlobalScopes()
            ->active()
            ->whereNotNull('bing_url')
            ->where('bing_url', '!=', '')
            ->whereRaw('id % 7 = ?', [now()->dayOfWeek])
            ->eachById(function (Site $site) use ($spacing, &$position): void {
                try {
                    CollectBingPageStatsForSite::dispatch($site)->delay(now()->addMinutes($position * $spacing));
                    $position++;
                } catch (Throwable $e) {
                    Log::warning('CollectBingPageStats: site dispatch failed', [
                        'site_id' => $site->id, 'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
