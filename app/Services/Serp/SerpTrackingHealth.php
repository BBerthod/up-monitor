<?php

namespace App\Services\Serp;

use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SerpTrackingHealth
{
    public function forSite(Site $site, ?int $minImpressions = null): array
    {
        $minImpressions ??= (int) config('monitoring.keyword_serp.health_min_impressions', 20);
        $now = CarbonImmutable::now('UTC');
        $from = $now->startOfDay()->subDays(7);
        $to = $now->startOfDay();
        $topTen = DB::table('tracked_keyword_daily')->select('tracked_keyword_id')
            ->whereIn('tracked_keyword_id', DB::table('tracked_keywords')->select('id')->where('site_id', $site->id)->where('active', true))
            ->where('day', '>=', $from->toDateString())->where('day', '<', $to->toDateString())
            ->where('impressions', '>', 0)->whereNotNull('position')
            ->groupBy('tracked_keyword_id')
            ->havingRaw('SUM(position * impressions) / SUM(impressions) <= 10')
            ->havingRaw('SUM(position * impressions) / SUM(impressions) > 0');
        $gsc = (clone $topTen)->havingRaw('SUM(impressions) >= ?', [$minImpressions]);
        $belowMinimum = DB::query()->fromSub((clone $topTen)->havingRaw('SUM(impressions) < ?', [$minImpressions]), 'below')->count();
        $snapshots = DB::table('serp_snapshots as s')
            ->join('tracked_keywords as k', 'k.id', '=', 's.tracked_keyword_id')
            ->where('k.site_id', $site->id)->where('k.active', true)
            ->where('s.checked_at', '>=', $from)->where('s.checked_at', '<', $to)
            ->whereIn('s.tracked_keyword_id', $gsc);
        $total = (clone $snapshots)->count();
        $missing = (clone $snapshots)->whereNull('s.position')->count();

        return [
            'from' => $from->toIso8601String(),
            'to_exclusive' => $to->toIso8601String(),
            'min_impressions' => $minImpressions,
            'keywords_below_min_impressions' => $belowMinimum,
            'eligible_snapshots' => $total,
            'snapshots_without_position' => $missing,
            'share_without_position' => $total > 0 ? $missing / $total : null,
        ];
    }
}
