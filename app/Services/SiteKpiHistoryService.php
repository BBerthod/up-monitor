<?php

namespace App\Services;

use App\Models\KpiSnapshot;
use App\Models\Site;

/**
 * Daily history of the KPI snapshots collected for one site.
 *
 * The `site` column is a hostname, written in two shapes depending on the
 * collector. GSC, GA4, Bing, TTFB and health_score use
 * KpiCollector::siteNameFromUrl() (leading "www." stripped); AdSense, CrUX and
 * Amazon use the raw primary_domain. Both keys are read, restricted to the rows
 * of this site_id: a hostname another team also declares serves its rows to
 * nobody else, and a row left without a site by the backfill to nobody at all.
 *
 * The values are rolling aggregates (period_days is 28, 30 for Amazon, 1 for
 * TTFB and health_score), not daily figures. Nothing is summed or recomputed
 * here: each series carries its period_days and the points are the stored
 * values, one per day.
 */
class SiteKpiHistoryService
{
    public function __construct(private KpiCollector $collector) {}

    /**
     * @param  list<string>|null  $metrics  "source.metric" keys to keep; a key may use "*" as a
     *                                      wildcard (e.g. "amazon.earnings_*d"). Null keeps every series.
     * @return array{days: int, series: list<array{key: string, source: string, metric: string, period_days: int|null, currency: string|null, points: list<array{date: string, value: float}>}>}
     */
    public function history(Site $site, int $days, ?array $metrics = null): array
    {
        $days = max(1, $days);
        $metrics = $metrics !== null ? array_values(array_unique($metrics)) : null;

        if ($metrics === []) {
            return ['days' => $days, 'series' => []];
        }

        // Calendar days, today included: days=30 covers today and the 29 days before.
        $since = now()->subDays($days - 1)->startOfDay();

        // One row per (source, metric, day): the most recent capture of that day.
        $query = KpiSnapshot::query()
            ->selectRaw('DISTINCT ON (source, metric, captured_at::date) source, metric, period_days, value, meta, captured_at::date AS day')
            ->where('site_id', $site->id)
            ->whereIn('site', $this->siteKeys($site))
            ->where('captured_at', '>=', $since)
            ->whereNotNull('value')
            ->orderByRaw('source, metric, captured_at::date, captured_at DESC');

        if ($metrics !== null) {
            $query->where(function ($where) use ($metrics): void {
                foreach ($metrics as $key) {
                    [$source, $metric] = array_pad(explode('.', $key, 2), 2, '');

                    $where->orWhere(fn ($clause) => $clause
                        ->where('source', $source)
                        ->where('metric', 'like', str_replace('*', '%', $metric)));
                }
            });
        }

        $series = [];

        foreach ($query->get() as $row) {
            $source = $row->source->value;
            $key = $source.'.'.$row->metric;

            // LIKE also treats "_" as a wildcard: confirm the exact key in PHP.
            if ($metrics !== null && ! $this->matchesAny($key, $metrics)) {
                continue;
            }

            $series[$key] ??= [
                'key' => $key,
                'source' => $source,
                'metric' => $row->metric,
                'period_days' => null,
                'currency' => null,
                'points' => [],
            ];

            // Rows arrive by ascending day: the last one seen is the latest known.
            $series[$key]['period_days'] = $row->period_days;
            $series[$key]['currency'] = $row->meta['currency'] ?? $series[$key]['currency'];
            $series[$key]['points'][] = [
                'date' => (string) $row->getAttribute('day'),
                'value' => (float) $row->value,
            ];
        }

        ksort($series);

        return ['days' => $days, 'series' => array_values($series)];
    }

    /**
     * The two hostname shapes under which this site's snapshots are stored.
     *
     * @return list<string>
     */
    private function siteKeys(Site $site): array
    {
        $keys = [
            $this->collector->siteNameFromUrl('https://'.$site->resolvedPrimaryDomain()),
            $site->primary_domain,
        ];

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matchesAny(string $key, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $key)) {
                return true;
            }
        }

        return false;
    }
}
