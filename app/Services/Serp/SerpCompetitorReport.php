<?php

namespace App\Services\Serp;

use App\Models\Site;
use Illuminate\Support\Facades\DB;

class SerpCompetitorReport
{
    /** @return list<array{domain: string, keywords: int, avg_position: float, best_position: int}> */
    public function forSite(Site $site, int $days = 28, int $limit = 20): array
    {
        $latestSnapshot = DB::table('serp_snapshots as latest')
            ->select('latest.id')
            ->whereColumn('latest.tracked_keyword_id', 'tracked_keywords.id')
            ->orderByDesc('latest.checked_at')->orderByDesc('latest.id')
            ->limit(1);

        // One position per domain and keyword prevents multiple URLs inflating its weight.
        $positions = DB::table('tracked_keywords')
            ->join('serp_snapshots', 'serp_snapshots.tracked_keyword_id', '=', 'tracked_keywords.id')
            ->join('serp_results', 'serp_results.serp_snapshot_id', '=', 'serp_snapshots.id')
            ->where('tracked_keywords.site_id', $site->id)
            ->where('tracked_keywords.active', true)
            ->where('serp_snapshots.id', '=', $latestSnapshot)
            ->where('serp_snapshots.checked_at', '>=', now()->subDays($days))
            ->where('serp_results.type', 'organic')
            ->where('serp_results.rank_group', '<=', 10)
            ->where('serp_results.is_ours', false)
            ->whereNotNull('serp_results.domain')
            ->where('serp_results.domain', '!=', '')
            ->select('serp_results.domain', 'tracked_keywords.id')
            ->selectRaw('MIN(serp_results.rank_group) as position')
            ->groupBy('serp_results.domain', 'tracked_keywords.id');

        return DB::query()->fromSub($positions, 'positions')
            ->select('domain')
            ->selectRaw('COUNT(*) as keywords, AVG(position) as avg_position, MIN(position) as best_position')
            ->groupBy('domain')
            ->havingRaw('COUNT(*) >= 2')
            ->orderByDesc('keywords')->orderBy('avg_position')->orderBy('domain')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => [
                'domain' => $row->domain,
                'keywords' => (int) $row->keywords,
                'avg_position' => round((float) $row->avg_position, 1),
                'best_position' => (int) $row->best_position,
            ])->all();
    }
}
