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

class CollectBingBacklinks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(): void
    {
        Site::withoutGlobalScopes()->where('is_active', true)
            ->whereHas('trackedKeywords', fn ($query) => $query->where('active', true)->where('tier', '!=', 'paused'))
            ->eachById(function (Site $site): void {
                try {
                    CollectBingBacklinksForSite::dispatch($site);
                } catch (Throwable $e) {
                    Log::warning('CollectBingBacklinks: site dispatch failed', [
                        'site_id' => $site->id, 'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
