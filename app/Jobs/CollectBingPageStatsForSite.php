<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Seo\BingPageStatsCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One GetPageStats call for one site. Single attempt: the Bing account is
 * shared and capped per day, and next week's call overlaps this one anyway.
 */
class CollectBingPageStatsForSite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly Site $site)
    {
        $this->onQueue('default');
    }

    public function handle(BingPageStatsCollector $collector): void
    {
        Log::info('CollectBingPageStats: completed', [
            'site_id' => $this->site->id,
            'rows' => $collector->collect($this->site),
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('CollectBingPageStats job failed', [
            'site_id' => $this->site->id,
            'error' => $e->getMessage(),
        ]);
    }
}
