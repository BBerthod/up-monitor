<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Seo\UrlInspectionCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CollectUrlIndexStatesForSite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // 200 inspections per site per day fit within 600 s with calls well under one second each.
    public int $timeout = 600;

    public function __construct(public readonly Site $site)
    {
        $this->onQueue('monitors');
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('CollectUrlIndexStates:'.$this->site->id))->dontRelease()->expireAfter(660)];
    }

    public function handle(UrlInspectionCollector $collector): void
    {
        try {
            $collector->collect($this->site, (int) config('monitoring.url_inspection.daily_budget_per_site', 200));
        } catch (Throwable $e) {
            Log::warning('CollectUrlIndexStates: site collection failed', [
                'site_id' => $this->site->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
