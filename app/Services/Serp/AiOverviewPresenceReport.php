<?php

namespace App\Services\Serp;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Support\Facades\DB;

class AiOverviewPresenceReport
{
    /**
     * @return array{snapshots: int, with_ai_overview: int, citing_us: int, share_citing: float|null, keywords: list<array{keyword: string, market: string, cites_us: bool|null}>}
     */
    public function forSite(Site $site, int $days = 28): array
    {
        $cutoff = now()->subDays($days);
        $counts = DB::table('serp_snapshots')
            ->join('tracked_keywords', 'tracked_keywords.id', '=', 'serp_snapshots.tracked_keyword_id')
            ->where('tracked_keywords.site_id', $site->id)
            ->where('serp_snapshots.checked_at', '>=', $cutoff)
            ->selectRaw('COUNT(*) as snapshots')
            ->selectRaw('SUM(CASE WHEN has_ai_overview = ? THEN 1 ELSE 0 END) as with_ai_overview', [true])
            ->selectRaw('SUM(CASE WHEN has_ai_overview = ? AND ai_overview_cites_us = ? THEN 1 ELSE 0 END) as citing_us', [true, true])
            ->first();

        $withAiOverview = (int) $counts->with_ai_overview;
        $citingUs = (int) $counts->citing_us;
        $keywords = $site->trackedKeywords()
            ->with(['latestSnapshot' => fn ($query) => $query->where('checked_at', '>=', $cutoff)])
            ->orderBy('keyword')->orderBy('market')
            ->get()
            ->filter(fn (TrackedKeyword $keyword): bool => $keyword->latestSnapshot?->has_ai_overview === true)
            ->map(fn (TrackedKeyword $keyword): array => [
                'keyword' => $keyword->keyword,
                'market' => $keyword->market,
                'cites_us' => $keyword->latestSnapshot->ai_overview_cites_us,
            ])->values()->all();

        return [
            'snapshots' => (int) $counts->snapshots,
            'with_ai_overview' => $withAiOverview,
            'citing_us' => $citingUs,
            'share_citing' => $withAiOverview > 0 ? round($citingUs / $withAiOverview, 3) : null,
            'keywords' => $keywords,
        ];
    }
}
