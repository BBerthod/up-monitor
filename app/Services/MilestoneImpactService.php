<?php

namespace App\Services;

use App\Enums\MilestoneMetric;
use App\Enums\MilestoneStatus;
use App\Enums\MilestoneVerdict;
use App\Enums\SearchEngine;
use App\Models\SeoDaily;
use App\Models\SiteMilestone;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Measures what a milestone did to the Google series of its site: the same metric
 * over the 28 days before and the 28 days after the intervention, the first week
 * after it being left out (a change takes days to be crawled and reflected).
 *
 * The verdict says how much the metric moved, never whether that is good: a
 * "clear" effect can be a drop. A comparison on too little data is reported as
 * unreadable rather than as a percentage that would mislead.
 */
class MilestoneImpactService
{
    /** Length of each compared window, in days. */
    public const WINDOW_DAYS = 28;

    /** Days skipped right after the milestone before the "after" window starts. */
    public const OFFSET_DAYS = 7;

    /** A milestone younger than this has no complete "after" window yet. */
    public const MIN_AGE_DAYS = 35;

    /** Days of data a window needs to be readable. */
    public const MIN_DAYS_PER_WINDOW = 21;

    /** Floors on the "before" side below which a percentage is noise. */
    public const MIN_CLICKS_BEFORE = 10;

    public const MIN_IMPRESSIONS = 100;

    /** |delta| in percent from which the effect is called clear, then weak. */
    public const CLEAR_DELTA_PCT = 20.0;

    public const WEAK_DELTA_PCT = 5.0;

    /** Metrics the Search Console series can answer; any other expected metric falls back to clicks. */
    private const MEASURABLE = [
        MilestoneMetric::CLICKS,
        MilestoneMetric::IMPRESSIONS,
        MilestoneMetric::CTR,
        MilestoneMetric::POSITION,
    ];

    /**
     * Pure computation, nothing is written. Null when the milestone cannot be measured:
     * not confirmed, shared by every site, or too recent for a complete "after" window.
     *
     * @return array{metric: MilestoneMetric, before: ?float, after: ?float, delta_pct: ?float, verdict: MilestoneVerdict}|null
     */
    public function measure(SiteMilestone $milestone, SearchEngine $engine = SearchEngine::GOOGLE, ?Collection $rows = null): ?array
    {
        if ($milestone->status !== MilestoneStatus::CONFIRMED || $milestone->site_id === null) {
            return null;
        }

        $day = $milestone->occurred_on->copy()->startOfDay();

        if ($day->greaterThan(now()->startOfDay()->subDays(self::MIN_AGE_DAYS))) {
            return null;
        }

        $beforeFrom = $day->copy()->subDays(self::WINDOW_DAYS);
        $beforeTo = $day->copy()->subDay();
        $afterFrom = $day->copy()->addDays(self::OFFSET_DAYS);
        $afterTo = $day->copy()->addDays(self::OFFSET_DAYS + self::WINDOW_DAYS - 1);

        $rows ??= SeoDaily::query()
            ->where('site_id', $milestone->site_id)
            ->where('engine', $engine->value)
            ->whereBetween('day', [$beforeFrom->toDateString(), $afterTo->toDateString()])
            ->get();

        $before = $this->window($rows, $beforeFrom, $beforeTo);
        $after = $this->window($rows, $afterFrom, $afterTo);

        $metric = in_array($milestone->expected_metric, self::MEASURABLE, true)
            ? $milestone->expected_metric
            : MilestoneMetric::CLICKS;

        $beforeValue = $engine === SearchEngine::BING && $metric === MilestoneMetric::CTR
            ? $this->weeklyCtr($rows, $beforeFrom, $beforeTo) : $this->value($metric, $before);
        $afterValue = $engine === SearchEngine::BING && $metric === MilestoneMetric::CTR
            ? $this->weeklyCtr($rows, $afterFrom, $afterTo) : $this->value($metric, $after);

        $deltaPct = null;
        $verdict = MilestoneVerdict::UNREADABLE;

        if ($beforeValue !== null && $afterValue !== null && $beforeValue != 0.0 && $this->isReadable($metric, $before, $after)) {
            $deltaPct = round(($afterValue - $beforeValue) / $beforeValue * 100, 2);
            $verdict = $this->verdict($deltaPct);
        }

        return [
            'metric' => $metric,
            'before' => $beforeValue !== null ? round($beforeValue, 4) : null,
            'after' => $afterValue !== null ? round($afterValue, 4) : null,
            'delta_pct' => $deltaPct,
            'verdict' => $verdict,
            'impression_swing' => $before['impressions'] > 0
                ? abs($after['impressions'] - $before['impressions']) / $before['impressions'] > 0.5
                : $after['impressions'] > 0,
        ];
    }

    /** Equal weight for each seven-day bucket anchored to the window start.
     * Zero-impression weeks have no CTR and are omitted, never treated as zero.
     */
    private function weeklyCtr(Collection $rows, CarbonInterface $from, CarbonInterface $to): ?float
    {
        $weeks = [];
        foreach ($rows as $row) {
            if ($row->day->toDateString() < $from->toDateString() || $row->day->toDateString() > $to->toDateString()) {
                continue;
            }
            // Calendar dates in UTC avoid fractional days across DST changes.
            $start = \Illuminate\Support\Carbon::parse($from->toDateString(), 'UTC');
            $date = \Illuminate\Support\Carbon::parse($row->day->toDateString(), 'UTC');
            $week = intdiv((int) $start->diffInDays($date), 7);
            $weeks[$week] ??= ['clicks' => 0, 'impressions' => 0];
            $weeks[$week]['clicks'] += $row->clicks;
            $weeks[$week]['impressions'] += $row->impressions;
        }
        $ctrs = [];
        foreach ($weeks as $week) {
            if ($week['impressions'] > 0) {
                $ctrs[] = $week['clicks'] / $week['impressions'];
            }
        }

        return $ctrs === [] ? null : array_sum($ctrs) / count($ctrs);
    }

    /** Stores the measure on the milestone, or clears it when the milestone cannot be measured. */
    public function refresh(SiteMilestone $milestone): void
    {
        $impact = $this->measure($milestone);

        // The impact columns are not mass-assignable: only this service writes them.
        // The recomputation is not an edit of the milestone, so updated_at stays.
        SiteMilestone::withoutTimestamps(fn () => $milestone->forceFill([
            'impact_metric' => $impact['metric']->value ?? null,
            'impact_before' => $impact['before'] ?? null,
            'impact_after' => $impact['after'] ?? null,
            'impact_delta_pct' => $impact['delta_pct'] ?? null,
            'impact_verdict' => $impact['verdict'] ?? null,
            'impact_computed_at' => $impact !== null ? now() : null,
        ])->save());
    }

    /**
     * Refreshes every confirmed milestone attached to a site (one site when given).
     * Returns how many could be measured.
     */
    public function refreshAll(?int $siteId = null): int
    {
        $measured = 0;

        SiteMilestone::withoutGlobalScopes()
            ->confirmed()
            ->whereNotNull('site_id')
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->chunkById(100, function (Collection $milestones) use (&$measured): void {
                foreach ($milestones as $milestone) {
                    $this->refresh($milestone);

                    if ($milestone->impact_computed_at !== null) {
                        $measured++;
                    }
                }
            });

        return $measured;
    }

    /**
     * @param  Collection<int, SeoDaily>  $rows
     * @return array{days: int, clicks: int, impressions: int, positionWeighted: float, positionImpressions: int}
     */
    private function window(Collection $rows, CarbonInterface $from, CarbonInterface $to): array
    {
        $window = ['days' => 0, 'clicks' => 0, 'impressions' => 0, 'positionWeighted' => 0.0, 'positionImpressions' => 0];
        $fromDay = $from->toDateString();
        $toDay = $to->toDateString();

        foreach ($rows as $row) {
            $day = $row->day->toDateString();

            if ($day < $fromDay || $day > $toDay) {
                continue;
            }

            $window['days']++;
            $window['clicks'] += $row->clicks;
            $window['impressions'] += $row->impressions;

            if ($row->position !== null) {
                $window['positionWeighted'] += $row->position * $row->impressions;
                $window['positionImpressions'] += $row->impressions;
            }
        }

        return $window;
    }

    /** @param  array{days: int, clicks: int, impressions: int, positionWeighted: float, positionImpressions: int}  $window */
    private function value(MilestoneMetric $metric, array $window): ?float
    {
        if ($window['days'] === 0) {
            return null;
        }

        return match ($metric) {
            MilestoneMetric::CLICKS => (float) $window['clicks'],
            MilestoneMetric::IMPRESSIONS => (float) $window['impressions'],
            MilestoneMetric::CTR => $window['impressions'] > 0 ? $window['clicks'] / $window['impressions'] : null,
            MilestoneMetric::POSITION => $window['positionImpressions'] > 0 ? $window['positionWeighted'] / $window['positionImpressions'] : null,
            default => null,
        };
    }

    /**
     * @param  array{days: int, clicks: int, impressions: int, positionWeighted: float, positionImpressions: int}  $before
     * @param  array{days: int, clicks: int, impressions: int, positionWeighted: float, positionImpressions: int}  $after
     */
    private function isReadable(MilestoneMetric $metric, array $before, array $after): bool
    {
        if ($before['days'] < self::MIN_DAYS_PER_WINDOW || $after['days'] < self::MIN_DAYS_PER_WINDOW) {
            return false;
        }

        return match ($metric) {
            MilestoneMetric::CLICKS => $before['clicks'] >= self::MIN_CLICKS_BEFORE,
            MilestoneMetric::IMPRESSIONS => $before['impressions'] >= self::MIN_IMPRESSIONS,
            default => $before['impressions'] >= self::MIN_IMPRESSIONS && $after['impressions'] >= self::MIN_IMPRESSIONS,
        };
    }

    private function verdict(float $deltaPct): MilestoneVerdict
    {
        $magnitude = abs($deltaPct);

        return match (true) {
            $magnitude >= self::CLEAR_DELTA_PCT => MilestoneVerdict::CLEAR,
            $magnitude >= self::WEAK_DELTA_PCT => MilestoneVerdict::WEAK,
            default => MilestoneVerdict::NONE,
        };
    }
}
