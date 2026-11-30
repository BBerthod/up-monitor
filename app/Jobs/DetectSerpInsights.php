<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Serp\SerpInsightService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class DetectSerpInsights implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(SerpInsightService $service): void
    {
        // Scheduled analysis must cover all teams, regardless of the current tenant.
        Site::withoutGlobalScopes()
            ->where('is_active', true)
            ->whereHas('trackedKeywords')
            ->eachById(function (Site $site) use ($service): void {
                try {
                    $service->detectForSite($site);
                } catch (Throwable $e) {
                    Log::warning('DetectSerpInsights: site analysis failed', [
                        'site_id' => $site->id,
                        'team_id' => $site->team_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
