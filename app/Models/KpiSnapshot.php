<?php

namespace App\Models;

use App\Enums\KpiSource;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KpiSnapshot extends Model
{
    use HasFactory;

    protected $fillable = [
        'site',
        'site_id',
        'source',
        'metric',
        'value',
        'period_days',
        'captured_at',
        'meta',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'source' => KpiSource::class,
        'value' => 'decimal:4',
        'period_days' => 'integer',
        'captured_at' => 'datetime',
        'meta' => 'array',
    ];

    /**
     * Rows stored under the hostname key $site, for one owner.
     *
     * A hostname is free text that sites of different teams can share, so a read
     * made for a site passes its id: only that site's rows under the key are kept.
     * A row of another site, or one whose owner the backfill could not tell apart
     * (site_id NULL), is never served to it. A read without a site id (monitor
     * without a site) only sees the rows written without a site: never those of a
     * site that shares the hostname.
     */
    public function scopeForSite(Builder $query, string $site, ?int $siteId = null): Builder
    {
        return $query->where('site', $site)
            ->when(
                $siteId !== null,
                fn (Builder $query) => $query->where('site_id', $siteId),
                fn (Builder $query) => $query->whereNull('site_id'),
            );
    }

    /**
     * Latest snapshot for a given (site, source, metric) tuple.
     */
    public static function latestFor(string $site, KpiSource $source, string $metric, ?int $siteId = null): ?self
    {
        return static::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->latest('captured_at')
            ->first();
    }

    /**
     * Snapshot closest to $date within +/- $toleranceDays calendar days.
     *
     * The window is loaded and the closest row picked in PHP: the tolerance is
     * a handful of rows per tuple, and the distance is clearer to read here
     * than in SQL. On a tie the earlier snapshot wins.
     */
    public static function nearestTo(
        string $site,
        KpiSource $source,
        string $metric,
        CarbonInterface $date,
        int $toleranceDays,
        ?int $siteId = null,
    ): ?self {
        $candidates = static::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->whereBetween('captured_at', [
                $date->copy()->subDays($toleranceDays)->startOfDay(),
                $date->copy()->addDays($toleranceDays)->endOfDay(),
            ])
            ->orderBy('captured_at')
            ->get();

        return $candidates
            ->sortBy(fn (self $snapshot) => abs($snapshot->captured_at->diffInSeconds($date, false)))
            ->first();
    }

    /**
     * Latest value for every (site, source, metric) combination requested, in
     * a single query.
     *
     * latestFor() costs one query per tuple, which a portfolio page multiplies
     * by sites × metrics: the KPI & Trends page issued 28 of them for four
     * sites and would issue ninety for a portfolio of fifteen. DISTINCT ON
     * walks the (site_id, source, metric, captured_at) index once instead.
     *
     * Each site only reads its own rows under its hostname key (see
     * scopeForSite). The result is keyed by site id, then by "{source}|{metric}".
     * A combination that was never captured is absent rather than null.
     *
     * @param  array<int, string>  $sites  site id => hostname key
     * @param  list<array{KpiSource, string}>  $metrics  [source, metric] pairs
     * @return array<int, array<string, float|null>>
     */
    public static function latestValuesFor(array $sites, array $metrics): array
    {
        if ($sites === [] || $metrics === []) {
            return [];
        }

        $rows = static::query()
            ->selectRaw('DISTINCT ON (site_id, source, metric) site_id, source, metric, value')
            ->where(function ($query) use ($sites) {
                foreach ($sites as $siteId => $site) {
                    $query->orWhere(fn ($clause) => $clause->forSite($site, $siteId));
                }
            })
            ->where(function ($query) use ($metrics) {
                foreach ($metrics as [$source, $metric]) {
                    $query->orWhere(fn ($clause) => $clause
                        ->where('source', $source->value)
                        ->where('metric', $metric));
                }
            })
            // Must lead with the DISTINCT ON columns; captured_at DESC then
            // picks the most recent row within each group.
            ->orderByRaw('site_id, source, metric, captured_at DESC')
            ->get();

        $values = [];

        foreach ($rows as $row) {
            $source = $row->source instanceof KpiSource ? $row->source->value : (string) $row->source;
            $values[$row->site_id][$source.'|'.$row->metric] = $row->value !== null
                ? (float) $row->value
                : null;
        }

        return $values;
    }

    /**
     * Average value for a site/source/metric over the last N days.
     * Returns null when there are no snapshots in the window.
     */
    public static function averageOver(string $site, KpiSource $source, string $metric, int $days, ?int $siteId = null): ?float
    {
        $result = static::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->where('captured_at', '>=', now()->subDays($days))
            ->avg('value');

        return $result !== null ? (float) $result : null;
    }

    /**
     * Lowest value for a site/source/metric over the last N days.
     * Returns null when there are no snapshots in the window.
     */
    public static function minimumOver(string $site, KpiSource $source, string $metric, int $days, ?int $siteId = null): ?float
    {
        $result = static::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->where('captured_at', '>=', now()->subDays($days))
            ->min('value');

        return $result !== null ? (float) $result : null;
    }

    /**
     * Average value over a custom day window [now - $fromDaysAgo, now - $toDaysAgo].
     *
     * Use this to query a shifted window rather than "the last N days". Typical
     * use-case: compare this week (averageOver 7) against last week (averageBetween 14, 7).
     *
     * Returns null when there are no snapshots in the window.
     */
    public static function averageBetween(
        string $site,
        KpiSource $source,
        string $metric,
        int $fromDaysAgo,
        int $toDaysAgo,
        ?int $siteId = null,
    ): ?float {
        $result = static::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->whereBetween('captured_at', [
                now()->subDays($fromDaysAgo),
                now()->subDays($toDaysAgo),
            ])
            ->avg('value');

        return $result !== null ? (float) $result : null;
    }
}
