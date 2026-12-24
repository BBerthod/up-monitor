<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Keywords\KeywordRevenueAttributor;
use App\Services\Keywords\TrackedKeywordDailyCollector;
use App\Services\Seo\AiReferralCollector;
use App\Services\Seo\PageRevenueCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls one site's detailed search data: tracked keyword positions, sessions
 * referred by AI assistants, and revenue per landing page.
 *
 * Kept apart from CollectSeoDaily: these reads are the heavy part (up to four
 * 25,000-row Search Console pages and several GA4 reports), and bundled with
 * the daily series under its 180 s budget they took the series down with them
 * when they overran. Dispatched per site by DispatchKpiCollection. Single
 * attempt: the next daily run re-reads the recent window.
 */
class CollectSeoDetails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Worst case is about a dozen 30 s HTTP calls. Must stay under the redis
    // retry_after minus its margin (tests/Unit/QueueRetryAfterTest).
    public int $timeout = 600;

    public function __construct(public readonly Site $site)
    {
        $this->onQueue('default');
    }

    public function handle(TrackedKeywordDailyCollector $keywords, AiReferralCollector $aiReferrals, PageRevenueCollector $pageRevenue, KeywordRevenueAttributor $revenueAttributor): void
    {
        // Each read is isolated: one failing source must not skip the others.
        try {
            $keywords->collect($this->site);
        } catch (Throwable $e) {
            Log::warning('CollectSeoDetails: keyword collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $aiReferrals->collect($this->site, now()->subDays(3)->startOfDay(), now()->subDay()->startOfDay());
        } catch (Throwable $e) {
            Log::warning('CollectSeoDetails: AI referral collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $pageRevenue->collect($this->site, now()->subDays(3)->startOfDay(), now()->subDay()->startOfDay());
            $revenueAttributor->attribute($this->site);
        } catch (Throwable $e) {
            Log::warning('CollectSeoDetails: page revenue collection failed', [
                'site_id' => $this->site->id,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('CollectSeoDetails: completed', ['site_id' => $this->site->id]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('CollectSeoDetails job failed', [
            'site_id' => $this->site->id,
            'error' => $e->getMessage(),
        ]);
    }
}
