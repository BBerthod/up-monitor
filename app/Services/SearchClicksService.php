<?php

namespace App\Services;

use App\Enums\SearchEngine;
use App\Models\Site;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Search clicks of a site, Google and Bing added together, read from seo_daily.
 *
 * Each engine has its own reporting lag, so its 28-day window ends on its own
 * last stored day (not on today). The previous window is the 28 days before it.
 * An engine whose last row is more than STALE_AFTER_DAYS old is ignored, so a
 * broken collector does not drag the total down. The previous total is only
 * given when EVERY engine counted in the total has enough history, otherwise
 * the change would compare a two-engine total with a one-engine one.
 *
 * No team check here: callers verify access on the site first (seo_daily has
 * no team_id).
 */
class SearchClicksService
{
    public const WINDOW_DAYS = 28;

    public const STALE_AFTER_DAYS = 10;

    /**
     * @return array{total: int|null, previous: int|null, change_pct: float|null, google: array{clicks: int, previous: int|null, to: string}|null, bing: array{clicks: int, previous: int|null, to: string}|null}
     */
    public function forSite(Site $site, ?CarbonInterface $asOf = null): array
    {
        return $this->forSites([$site->id], $asOf)[$site->id];
    }

    /**
     * One grouped query for any number of sites.
     *
     * @param  iterable<int>  $siteIds
     * @param  CarbonInterface|null  $asOf  Last day taken into account (default today); used by the
     *                                      reports, which look at the end of a past period.
     * @return array<int, array{total: int|null, previous: int|null, change_pct: float|null, google: array{clicks: int, previous: int|null, to: string}|null, bing: array{clicks: int, previous: int|null, to: string}|null}>
     */
    public function forSites(iterable $siteIds, ?CarbonInterface $asOf = null): array
    {
        $ids = [];
        foreach ($siteIds as $id) {
            $ids[(int) $id] = (int) $id;
        }
        $ids = array_values($ids);

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['total' => null, 'previous' => null, 'change_pct' => null, 'google' => null, 'bing' => null];
        }

        if ($ids === []) {
            return $result;
        }

        $asOfDay = ($asOf ?? now())->toDateString();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $window = self::WINDOW_DAYS;
        $reach = $window * 2;

        $rows = DB::select(
            "SELECT s.site_id, s.engine, l.last_day, l.first_day,
                    SUM(CASE WHEN s.day > l.last_day - {$window} THEN s.clicks ELSE 0 END) AS current_clicks,
                    SUM(CASE WHEN s.day <= l.last_day - {$window} THEN s.clicks ELSE 0 END) AS previous_clicks
             FROM seo_daily s
             JOIN (
                 SELECT site_id, engine, MAX(day) AS last_day, MIN(day) AS first_day
                 FROM seo_daily
                 WHERE site_id IN ({$placeholders}) AND day <= ?
                 GROUP BY site_id, engine
             ) l ON l.site_id = s.site_id AND l.engine = s.engine
             WHERE s.day > l.last_day - {$reach} AND s.day <= l.last_day
             GROUP BY s.site_id, s.engine, l.last_day, l.first_day",
            [...$ids, $asOfDay],
        );

        $staleBefore = ($asOf ?? now())->copy()->subDays(self::STALE_AFTER_DAYS)->toDateString();

        /** @var array<int, array<string, array{clicks: int, previous: int|null, to: string}>> $engines */
        $engines = [];

        foreach ($rows as $row) {
            $lastDay = substr((string) $row->last_day, 0, 10);

            if ($lastDay < $staleBefore) {
                continue;
            }

            // Previous window starts on last_day - 55: history must reach that day.
            $previousStart = date('Y-m-d', strtotime($lastDay.' -'.($reach - 1).' days'));
            $hasPrevious = substr((string) $row->first_day, 0, 10) <= $previousStart;

            $engines[(int) $row->site_id][(string) $row->engine] = [
                'clicks' => (int) $row->current_clicks,
                'previous' => $hasPrevious ? (int) $row->previous_clicks : null,
                'to' => $lastDay,
            ];
        }

        foreach ($engines as $siteId => $byEngine) {
            $google = $byEngine[SearchEngine::GOOGLE->value] ?? null;
            $bing = $byEngine[SearchEngine::BING->value] ?? null;
            $counted = array_values(array_filter([$google, $bing]));

            if ($counted === []) {
                continue;
            }

            $total = array_sum(array_column($counted, 'clicks'));
            $allPrevious = ! in_array(null, array_column($counted, 'previous'), true);
            $previous = $allPrevious ? array_sum(array_column($counted, 'previous')) : null;

            $result[$siteId] = [
                'total' => $total,
                'previous' => $previous,
                'change_pct' => $previous !== null && $previous > 0
                    ? round(($total - $previous) / $previous * 100, 1)
                    : null,
                'google' => $google,
                'bing' => $bing,
            ];
        }

        return $result;
    }

    /**
     * Daily Google + Bing clicks over the last $days days, stopped on the last
     * day every present engine has reached (no fake drop at the end of the curve).
     *
     * @return list<array{day: string, clicks: int, google: int, bing: int}>
     */
    public function dailySeries(Site $site, int $days = 90, ?CarbonInterface $asOf = null): array
    {
        $days = max(1, $days);
        $asOfDay = ($asOf ?? now())->toDateString();
        $staleBefore = ($asOf ?? now())->copy()->subDays(self::STALE_AFTER_DAYS)->toDateString();

        $lastDays = DB::table('seo_daily')
            ->where('site_id', $site->id)
            ->where('day', '<=', $asOfDay)
            ->groupBy('engine')
            ->selectRaw('engine, MAX(day) AS last_day')
            ->pluck('last_day', 'engine')
            ->map(fn ($day) => substr((string) $day, 0, 10))
            ->filter(fn (string $day) => $day >= $staleBefore);

        if ($lastDays->isEmpty()) {
            return [];
        }

        $end = (string) $lastDays->min();
        $start = date('Y-m-d', strtotime($end.' -'.($days - 1).' days'));

        $series = [];

        $rows = DB::table('seo_daily')
            ->where('site_id', $site->id)
            ->whereIn('engine', $lastDays->keys()->all())
            ->where('day', '>=', $start)
            ->where('day', '<=', $end)
            ->orderBy('day')
            ->get(['engine', 'day', 'clicks']);

        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);
            $series[$day] ??= ['day' => $day, 'clicks' => 0, 'google' => 0, 'bing' => 0];
            $clicks = (int) $row->clicks;
            $series[$day]['clicks'] += $clicks;

            if ($row->engine === SearchEngine::GOOGLE->value) {
                $series[$day]['google'] += $clicks;
            } elseif ($row->engine === SearchEngine::BING->value) {
                $series[$day]['bing'] += $clicks;
            }
        }

        ksort($series);

        return array_values($series);
    }
}
