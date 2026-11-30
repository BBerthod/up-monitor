<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Seo\BingBacklinkCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CollectBingBacklinksForSite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly Site $site)
    {
        $this->onQueue('monitors');
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('CollectBingBacklinks:'.$this->site->id))->dontRelease()->expireAfter(660)];
    }

    public function handle(BingBacklinkCollector $collector): void
    {
        try {
            $collector->collect($this->site);
        } catch (Throwable $e) {
            Log::warning('CollectBingBacklinks: site collection failed', [
                'site_id' => $this->site->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
