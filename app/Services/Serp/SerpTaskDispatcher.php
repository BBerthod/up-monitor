<?php

namespace App\Services\Serp;

use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class SerpTaskDispatcher
{
    public function __construct(private SerpProviderRegistry $providers) {}

    /** @param Collection<int, TrackedKeyword> $keywords */
    public function dispatch(Collection $keywords, string $tier): int
    {
        try {
            $provider = $this->providers->forTier($tier);
            if ($keywords->isEmpty()) {
                return 0;
            }
            if (! $provider->isConfigured()) {
                Log::channel('serp')->warning('SERP dispatch deferred', ['provider' => $provider->name(), 'tier' => $tier, 'reason' => 'not_configured', 'count' => $keywords->count()]);

                return 0;
            }

            $requests = $keywords->map(fn (TrackedKeyword $keyword): array => [
                'tracked_keyword_id' => $keyword->id,
                'keyword' => $keyword->keyword,
                'location_code' => $keyword->location_code,
                'language_code' => $keyword->language_code,
                'depth' => $this->depthFor($keyword),
            ])->values()->all();

            $response = $provider->post($requests);
            $created = 0;
            foreach ($response['accepted'] as $accepted) {
                SerpTask::create([
                    'tracked_keyword_id' => $accepted['tracked_keyword_id'],
                    'provider' => $provider->name(),
                    'provider_task_id' => $accepted['provider_task_id'],
                    'depth' => $accepted['depth'],
                    'cost_usd' => $accepted['cost_usd'],
                    'status' => SerpTask::STATUS_POSTED,
                    'posted_at' => now(),
                ]);
                $created++;
            }
            foreach ($response['rejected'] as $rejected) {
                Log::channel('serp')->warning('SERP task rejected', ['provider' => $provider->name()] + $rejected);
            }
            foreach ($response['unconfirmed'] as $unconfirmed) {
                Log::channel('serp')->warning('SERP task unconfirmed', ['provider' => $provider->name()] + $unconfirmed);
            }

            return $created;
        } catch (Throwable $e) {
            Log::channel('serp')->warning('SERP dispatch failed', ['tier' => $tier, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /**
     * Ledger row for a task the provider ran although its POST reply was lost. The provider does
     * not return the price afterwards: it is estimated per page of ten results.
     */
    public function adopt(SerpProvider $provider, string $providerTaskId, TrackedKeyword $keyword, CarbonInterface $postedAt, bool $resolvedPoisonedResults = false): SerpTask
    {
        // No result was recorded since the lost POST, so the rule gives the depth that was asked.
        $depth = $this->depthFor($keyword);

        return SerpTask::create([
            'tracked_keyword_id' => $keyword->id,
            'provider' => $provider->name(),
            'provider_task_id' => $providerTaskId,
            'depth' => $depth,
            'cost_usd' => round((float) config('monitoring.keyword_serp.cost_per_serp_page_usd', 0.0006) * (intdiv($depth + 9, 10) + ($resolvedPoisonedResults ? 1 : 0)), 6),
            'status' => SerpTask::STATUS_POSTED,
            'posted_at' => $postedAt,
        ]);
    }

    private function depthFor(TrackedKeyword $keyword): int
    {
        return $keyword->last_position !== null
            && $keyword->last_position <= (int) config('monitoring.keyword_serp.depth_short_max_position', 7)
                ? 10 : (int) config('monitoring.keyword_serp.depth_default', 20);
    }
}
