<?php

namespace App\Services;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Support\SearchEngineClicks;
use Carbon\CarbonInterface;

/**
 * Five-level search-visibility trend for a site, read from kpi_snapshots.
 *
 * Unlike the old position-based health dimension, this compares volume
 * (clicks, else impressions) between two 28-day snapshots. Clicks are Google +
 * Bing, Bing counted only when it has both snapshots (SearchEngineClicks);
 * impressions are Google only. Average position
 * is reported for information only: it degrades when Google shows a site on new
 * distant queries even though visibility grows.
 *
 * A current snapshot older than monitoring.seo_trend.current_max_age_days is
 * ignored (the collection stalled, so there is no current trend to report).
 *
 * When last year's same two periods exist, the movement is divided by last
 * year's movement so a seasonal site that drops every November reads "stable".
 */
class SeoTrendService
{
    /**
     * $siteId restricts the read to that site's rows under the hostname (see
     * KpiSnapshot::scopeForSite); null, for a monitor without a site, reads only
     * the rows written without a site.
     *
     * `engines` lists the engines summed into current and previous (empty when
     * the data is insufficient).
     *
     * @return array{level: string, metric: ?string, current: ?float, previous: ?float, change_pct: ?float, adjusted_pct: ?float, seasonally_adjusted: bool, position: ?float, engines: list<string>}
     */
    public function forSite(string $site, ?int $siteId = null): array
    {
        $position = KpiSnapshot::latestFor($site, KpiSource::GSC, 'position_28d', $siteId);
        $position = $position !== null ? (float) $position->value : null;

        $cfg = config('monitoring.seo_trend');
        $anchor = now();

        // Clicks are Google + Bing; the impressions fallback stays Google only.
        $candidates = [
            ['clicks', SearchEngineClicks::SERIES, $cfg['min_clicks']],
            ['impressions', ['google' => [KpiSource::GSC, 'impressions_28d']], $cfg['min_impressions']],
        ];

        foreach ($candidates as [$name, $series, $minimum]) {
            $points = [];

            foreach ($series as $engine => [$source, $metric]) {
                $points[$engine] = $this->points($site, $siteId, $source, $metric, $anchor);
            }

            // An engine without a fresh current AND a previous snapshot is left out
            // of both sides (SearchEngineClicks::compare()).
            $comparison = SearchEngineClicks::compare($points);

            if ($comparison === null) {
                continue;
            }

            $current = $comparison['current'];
            $previous = $comparison['previous'];

            if (max($current, $previous) < $minimum) {
                continue;
            }

            $counted = array_intersect_key($series, array_flip($comparison['engines']));

            return $this->result($site, $siteId, $name, $counted, (float) $minimum, $current, $previous, $position, $anchor);
        }

        return $this->insufficient($position);
    }

    /**
     * Current and previous values of one engine's series.
     *
     * current is null when the latest snapshot is stale: a collection that stopped
     * weeks ago must not read as a trend, the "current" value would describe a
     * period long gone. Calendar-day bound, like nearestTo(), so the limit day is
     * kept whole. previous is the snapshot nearest to previous_days ago.
     *
     * @return array{previous: ?float, current: ?float}
     */
    private function points(string $site, ?int $siteId, KpiSource $source, string $metric, CarbonInterface $anchor): array
    {
        $cfg = config('monitoring.seo_trend');

        $currentSnapshot = KpiSnapshot::latestFor($site, $source, $metric, $siteId);
        $previousSnapshot = $this->nearest($site, $siteId, $source, $metric, $anchor->copy()->subDays((int) $cfg['previous_days']), (int) $cfg['previous_tolerance_days']);

        $fresh = $currentSnapshot !== null
            && ! $currentSnapshot->captured_at->lt($anchor->copy()->subDays((int) $cfg['current_max_age_days'])->startOfDay());

        return [
            'previous' => $previousSnapshot !== null ? (float) $previousSnapshot->value : null,
            'current' => $fresh ? (float) $currentSnapshot->value : null,
        ];
    }

    /**
     * The seasonal factor is read on the engines counted in the comparison that
     * also have both of last year's points (Bing has no year of history yet): when
     * Bing lacks them it comes from Google alone, and applies to the total.
     *
     * @param  array<string, array{KpiSource, string}>  $series  the engines counted, engine => [source, metric]
     * @return array{level: string, metric: string, current: float, previous: float, change_pct: ?float, adjusted_pct: ?float, seasonally_adjusted: bool, position: ?float, engines: list<string>}
     */
    private function result(
        string $site,
        ?int $siteId,
        string $name,
        array $series,
        float $minimum,
        float $current,
        float $previous,
        ?float $position,
        CarbonInterface $anchor,
    ): array {
        $base = [
            'metric' => $name,
            'current' => $current,
            'previous' => $previous,
            'position' => $position,
            'engines' => array_keys($series),
        ];

        // Growth from nothing has no percentage; above the volume floor it is
        // still the strongest possible upward signal.
        if ($previous <= 0.0) {
            return ['level' => 'strong_up', 'change_pct' => null, 'adjusted_pct' => null, 'seasonally_adjusted' => false] + $base;
        }

        // (a - b) * 100 / b rather than (a / b - 1) * 100: with whole-number
        // inputs it is exact, so a movement of exactly -10 is not read as -9.999...
        $change = ($current - $previous) * 100 / $previous;
        $adjusted = $change;
        $seasonal = false;

        $lastPoints = [];

        foreach ($series as $engine => [$source, $metric]) {
            $lastPoints[$engine] = [
                'previous' => $this->yearAgoValue($site, $siteId, $source, $metric, $anchor, (int) config('monitoring.seo_trend.previous_days')),
                'current' => $this->yearAgoValue($site, $siteId, $source, $metric, $anchor, 0),
            ];
        }

        $last = SearchEngineClicks::compare($lastPoints);
        $lastCurrent = $last['current'] ?? null;
        $lastPrevious = $last['previous'] ?? null;

        if (
            $lastCurrent !== null && $lastPrevious !== null
            && $lastCurrent > 0.0 && $lastPrevious > 0.0
            && max($lastCurrent, $lastPrevious) >= $minimum
        ) {
            $adjusted = ($current * $lastPrevious - $previous * $lastCurrent) * 100 / ($previous * $lastCurrent);
            $seasonal = true;
        }

        return [
            'level' => $this->levelFor($adjusted),
            'change_pct' => round($change, 1),
            'adjusted_pct' => round($adjusted, 1),
            'seasonally_adjusted' => $seasonal,
        ] + $base;
    }

    private function yearAgoValue(string $site, ?int $siteId, KpiSource $source, string $metric, CarbonInterface $anchor, int $extraDays): ?float
    {
        $date = $anchor->copy()->subDays((int) config('monitoring.seo_trend.yoy_days') + $extraDays);
        $snapshot = $this->nearest($site, $siteId, $source, $metric, $date, (int) config('monitoring.seo_trend.previous_tolerance_days'));

        return $snapshot !== null ? (float) $snapshot->value : null;
    }

    private function nearest(string $site, ?int $siteId, KpiSource $source, string $metric, CarbonInterface $date, int $tolerance): ?KpiSnapshot
    {
        return KpiSnapshot::nearestTo($site, $source, $metric, $date, $tolerance, $siteId);
    }

    private function levelFor(float $adjusted): string
    {
        // Rounded to absorb float noise before comparing against the thresholds.
        $adjusted = round($adjusted, 9);
        $small = (float) config('monitoring.seo_trend.level_small_pct');
        $strong = (float) config('monitoring.seo_trend.level_strong_pct');

        return match (true) {
            $adjusted >= $strong => 'strong_up',
            $adjusted >= $small => 'up',
            $adjusted <= -$strong => 'strong_down',
            $adjusted <= -$small => 'down',
            default => 'stable',
        };
    }

    /**
     * @return array{level: string, metric: null, current: null, previous: null, change_pct: null, adjusted_pct: null, seasonally_adjusted: bool, position: ?float, engines: list<string>}
     */
    private function insufficient(?float $position): array
    {
        return [
            'level' => 'insufficient_data',
            'metric' => null,
            'current' => null,
            'previous' => null,
            'change_pct' => null,
            'adjusted_pct' => null,
            'seasonally_adjusted' => false,
            'position' => $position,
            'engines' => [],
        ];
    }
}
