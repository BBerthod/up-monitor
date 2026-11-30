<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Keywords\KeywordRevenueAttributor;
use App\Services\Keywords\TrackedKeywordDailyCollector;
use App\Services\MilestoneImpactService;
use App\Services\Seo\AiReferralCollector;
use App\Services\Seo\PageRevenueCollector;
use App\Services\SeoDailyCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls one site's daily Search Console and Bing series into seo_daily.
 *
 * Dispatched per site by DispatchKpiCollection, so a slow engine delays only
 * this site. Single attempt: the next daily run re-reads the recent window.
 * Once the series is stored, the site's milestone effects are refreshed, so an
 * on-demand collection or a first backfill does not wait for the 04:30 run.
 */
class CollectSeoDaily implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly Site $site)
    {
        $this->onQueue('monitors');
    }

    public function handle(SeoDailyCollector $collector, MilestoneImpactService $impact, TrackedKeywordDailyCollector $keywords, AiReferralCollector $aiReferrals, PageRevenueCollector $pageRevenue, KeywordRevenueAttributor $revenueAttributor): void
    {
        $result = $collector->collect($this->site);

        // Keyword collection must not fail the site's existing daily series.
        try {
            $keywords->collect($this->site);
        } catch (Throwable $e) {
            Log::warning('CollectSeoDaily: keyword collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $aiReferrals->collect($this->site, now()->subDays(3)->startOfDay(), now()->subDay()->startOfDay());
        } catch (Throwable $e) {
            Log::warning('CollectSeoDaily: AI referral collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $pageRevenue->collect($this->site, now()->subDays(3)->startOfDay(), now()->subDay()->startOfDay());
            $revenueAttributor->attribute($this->site);
        } catch (Throwable $e) {
            Log::warning('CollectSeoDaily: page revenue collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        $measured = 0;

        // A failing measure must not fail the collection that already succeeded.
        try {
            $measured = $impact->refreshAll($this->site->id);
        } catch (Throwable $e) {
            Log::warning('CollectSeoDaily: milestone measure failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('CollectSeoDaily: completed', [
            'site_id' => $this->site->id,
            'google_days' => $result['google'],
            'bing_days' => $result['bing'],
            'milestones_measured' => $measured,
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('CollectSeoDaily job failed', [
            'site_id' => $this->site->id,
            'error' => $e->getMessage(),
        ]);
    }
}
