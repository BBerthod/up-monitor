<?php

namespace App\Services\Serp;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpResult;
use App\Models\Site;
use App\Services\InsightFindingSynchronizer;

class SerpInsightService
{
    public function __construct(private readonly InsightFindingSynchronizer $synchronizer) {}

    public function detectForSite(Site $site): int
    {
        $cutoff = now()->subDays((int) config('monitoring.keyword_serp.insight_max_snapshot_age_days', 35));
        $keywords = $site->trackedKeywords()
            ->where('active', true)
            ->where('tier', '!=', 'paused')
            ->with(['latestSnapshot' => fn ($query) => $query->where('checked_at', '>', $cutoff), 'latestSnapshot.results'])
            ->get();

        $mismatches = [];
        $blocks = [];
        $checkedThrough = null;
        $maxPosition = (int) config('monitoring.keyword_serp.feature_outrank_max_position', 5);

        foreach ($keywords as $keyword) {
            $snapshot = $keyword->latestSnapshot;
            if ($snapshot === null) {
                continue;
            }

            if ($checkedThrough === null || $snapshot->checked_at->gt($checkedThrough)) {
                $checkedThrough = $snapshot->checked_at;
            }

            // our_url guard: older snapshots stored false for unranked keywords.
            if ($snapshot->target_matched === false && $snapshot->our_url !== null) {
                $mismatches[] = [
                    'keyword' => $keyword->keyword,
                    'market' => $keyword->market,
                    'target_url' => $keyword->target_url,
                    'our_url' => $snapshot->our_url,
                    'position' => $snapshot->position,
                ];
            }

            if ($snapshot->position === null || $snapshot->position > $maxPosition) {
                continue;
            }

            $ourRank = $snapshot->results
                ->filter(fn (SerpResult $result): bool => $result->type === 'organic' && $result->is_ours)
                ->min('rank_absolute');

            if ($ourRank === null) {
                continue;
            }

            $features = $snapshot->results
                ->filter(fn (SerpResult $result): bool => $result->rank_absolute < $ourRank && match ($result->type) {
                    'featured_snippet' => ! $result->is_ours,
                    'ai_overview' => $snapshot->ai_overview_cites_us !== true,
                    'people_also_ask' => true,
                    default => false,
                })
                ->pluck('type')->unique()->sort()->values()->all();

            if ($features !== []) {
                $blocks[] = [
                    'keyword' => $keyword->keyword,
                    'market' => $keyword->market,
                    'position' => $snapshot->position,
                    'features' => $features,
                ];
            }
        }

        $sort = fn (array $a, array $b): int => [$a['position'] ?? PHP_INT_MAX, $a['keyword'], $a['market']]
            <=> [$b['position'] ?? PHP_INT_MAX, $b['keyword'], $b['market']];
        usort($mismatches, $sort);
        usort($blocks, $sort);

        $desired = [];
        foreach ([
            [
                InsightType::KEYWORD_TARGET_MISMATCH, InsightSeverity::WARNING, $mismatches,
                sprintf('%d keyword(s) rank with another page than their target — worst: "%s"', count($mismatches), $mismatches[0]['keyword'] ?? ''),
            ],
            [
                InsightType::SERP_FEATURE_OUTRANKS, InsightSeverity::INFO, $blocks,
                sprintf('%d keyword(s) sit below a Google block', count($blocks)),
            ],
        ] as [$type, $severity, $findings, $title]) {
            if ($findings === []) {
                continue;
            }

            $desired[] = [
                'type' => $type,
                'keys' => $this->keysOf($findings),
                'attributes' => [
                    'team_id' => $site->team_id,
                    'site_id' => $site->id,
                    'site' => $site->primary_domain,
                    'type' => $type,
                    'severity' => $severity,
                    'title' => $title,
                    'payload' => ['findings' => $findings, 'checked_through' => $checkedThrough?->toIso8601String()],
                    'detected_at' => now(),
                ],
            ];
        }

        // Updated in place: a recreated insight would lose notified_at and be alerted again every day.
        return $this->synchronizer->sync(
            Insight::withoutGlobalScopes()
                ->where('team_id', $site->team_id)
                ->where('site_id', $site->id)
                ->whereIn('type', [InsightType::KEYWORD_TARGET_MISMATCH->value, InsightType::SERP_FEATURE_OUTRANKS->value])
                ->whereNull('acknowledged_at'),
            $desired,
            fn (Insight $insight): array => $this->keysOf($insight->payload['findings'] ?? []),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<string>
     */
    private function keysOf(array $findings): array
    {
        return array_map(fn (array $finding): string => ($finding['keyword'] ?? '').'|'.($finding['market'] ?? ''), $findings);
    }
}
