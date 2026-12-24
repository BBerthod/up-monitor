<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\KeywordMetric;
use App\Models\Monitor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns the keyword history into two signals: keywords that lost rank, and
 * keywords served by more than one page.
 *
 * WHY THIS EXISTS
 * ───────────────
 * Up could already say a site's average position had moved. It could never say
 * WHICH keyword moved — which is where every ranking investigation actually
 * starts. Worse, an aggregate hides the interesting case entirely: a site can
 * hold a flat average while its best commercial keyword falls off page one,
 * because a hundred long-tail queries drifted up to compensate.
 *
 * TWO DETECTORS, ONE SERVICE
 * ──────────────────────────
 * Both signals share the same persisted history and lifecycle.
 *
 *  - DROP: a keyword that fell by a meaningful number of positions AND had
 *    enough impressions, in BOTH periods, for the move to mean anything. Below
 *    the current-period floor the position is an average over a few impressions
 *    and is noise; a keyword that really disappeared shows up at site level
 *    (TRAFFIC_CHANGE) rather than through its own position.
 *  - CANNIBALISATION: one query answered by several pages on the same day.
 *    Google picks one, usually not the one you would; the rest split authority.
 *    Not flagged when the best page leads the next one by a wide position gap.
 *    A page handover in progress (the leading page gained most of its share
 *    since an older capture) is not flagged: the 28-day window merely holds both
 *    the old and the new page while only one is served each day.
 *
 * WHY POSITION DELTAS ARE NOT SYMMETRIC
 * ─────────────────────────────────────
 * Falling from 3 to 8 and from 43 to 48 are both "minus five", and they are not
 * remotely the same event: the first leaves page one, the second moves within a
 * region nobody visits. Severity therefore keys off where the keyword LANDED,
 * not the size of the fall. Drop detection compares rolling windows rather
 * than two individual captures, with position weighted by impressions.
 */
class KeywordTrendService
{
    /**
     * One cannibalisation finding per site: the query list moves by a query or
     * so every day and must not turn the same finding into a new alert.
     */
    private const CANNIBALISATION_KEY = 'cannibalisation';

    public function __construct(
        private readonly KpiCollector $kpiCollector,
        private readonly InsightFindingSynchronizer $synchronizer = new InsightFindingSynchronizer,
    ) {}

    /**
     * Detect keyword drops and cannibalisation for a monitor's site.
     *
     * @return int Number of insights now reflecting a finding (created or kept).
     */
    public function detectForMonitor(Monitor $monitor): int
    {
        $site = $this->kpiCollector->siteNameFromUrl($monitor->url);

        $desired = array_values(array_filter([
            $this->detectDrops($monitor, $site),
            $this->detectCannibalisation($monitor, $site),
        ]));

        // Idempotence: the unacknowledged findings are synchronised on every run
        // so the list always reflects the current state, and an unchanged finding
        // keeps its notified_at instead of being alerted again. Matched on the SITE
        // (not the monitor): the run is dispatched against a "representative"
        // monitor for the hostname (see DispatchInsights), and that representative
        // can change between runs — matching on monitor_id left the previous
        // representative's insights orphaned forever, producing duplicate
        // KEYWORD_DROP / KEYWORD_CANNIBALISATION insights. site_id is stable
        // across representative changes; monitors with no Site fall back to
        // the hostname string.
        return $this->synchronizer->sync(
            Insight::withoutGlobalScopes()
                // Dropping the global scope drops tenant isolation with it. site_id
                // carries its own team, but the hostname fallback does not: two teams
                // monitoring the same domain would touch each other's insights.
                ->where('team_id', $monitor->team_id)
                ->when(
                    $monitor->site_id !== null,
                    fn ($query) => $query->where('site_id', $monitor->site_id),
                    fn ($query) => $query->where('site', $site),
                )
                ->whereIn('type', [
                    InsightType::KEYWORD_DROP->value,
                    InsightType::KEYWORD_CANNIBALISATION->value,
                ])
                ->whereNull('acknowledged_at'),
            $desired,
            fn (Insight $insight): array => match ($insight->type) {
                InsightType::KEYWORD_DROP => array_column($insight->payload['drops'] ?? [], 'query'),
                default => [self::CANNIBALISATION_KEY],
            },
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Keyword drops
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @return array{type: InsightType, keys: list<string>, attributes: array<string, mixed>}|null
     */
    private function detectDrops(Monitor $monitor, string $site): ?array
    {
        $windowDays = (int) config('monitoring.keyword_tracking.window_days', 84);
        $periodDays = (int) config('monitoring.keyword_tracking.comparison_period_days', 28);
        $minImpressions = (float) config('monitoring.keyword_tracking.drop_min_impressions', 100);
        $minCurrentImpressions = (float) config('monitoring.keyword_tracking.drop_min_current_impressions', 100);
        $minDelta = (float) config('monitoring.keyword_tracking.drop_min_positions', 5);
        $maxFromPosition = (float) config('monitoring.keyword_tracking.drop_max_from_position', 20);
        $minClicksLost = (float) config('monitoring.keyword_tracking.drop_min_clicks_lost', 5);
        $significantImpressions = (float) config('monitoring.keyword_tracking.drop_significant_impressions', 500);
        $criticalClickDeclinePct = (float) config('monitoring.keyword_tracking.drop_critical_click_decline_pct', 30);
        $criticalMinClicksLost = (float) config('monitoring.keyword_tracking.drop_critical_min_clicks_lost', 50);
        $topN = (int) config('monitoring.keyword_tracking.drop_top_n', 10);

        $currentPeriodStart = now()->subDays($periodDays);

        $snapshotsPerQuery = KeywordMetric::query()
            ->where('site', $site)
            ->where('captured_at', '>=', now()->subDays($windowDays))
            ->orderBy('captured_at')
            ->get()
            ->groupBy('query');

        if ($snapshotsPerQuery->isEmpty()) {
            return null;
        }

        $drops = [];

        foreach ($snapshotsPerQuery as $query => $snapshots) {
            $baselineSnapshots = $snapshots->filter(
                fn (KeywordMetric $snapshot): bool => $snapshot->captured_at->lt($currentPeriodStart)
            );
            $currentSnapshots = $snapshots->filter(
                fn (KeywordMetric $snapshot): bool => $snapshot->captured_at->gte($currentPeriodStart)
            );

            if ($baselineSnapshots->isEmpty() || $currentSnapshots->isEmpty()) {
                continue;
            }

            $before = $this->summariseWindow($baselineSnapshots);
            $now = $this->summariseWindow($currentSnapshots);

            // Each stored capture already covers trailing 28-day GSC data, so the
            // floor uses average impressions per capture instead of double-counting
            // overlapping captures by summing the whole window.
            if ($before['impressions'] < $minImpressions) {
                continue;
            }

            // The current window needs volume too: a position averaged over a handful
            // of impressions is noise, not a rank move. A keyword that really vanished
            // is visible at site level (TRAFFIC_CHANGE), not through its own position.
            if ($now['impressions'] < $minCurrentImpressions) {
                continue;
            }

            // Position is golf scoring: larger is worse, so a drop is positive.
            $delta = $now['position'] - $before['position'];

            if ($delta < $minDelta) {
                continue;
            }

            // A fall that starts beyond the first two pages happens where nobody looks.
            if ($before['position'] > $maxFromPosition) {
                continue;
            }

            // The loss must also be significant: clicks actually lost, or enough
            // impressions that the keyword mattered.
            if (max(0.0, $before['clicks'] - $now['clicks']) < $minClicksLost
                && $before['impressions'] < $significantImpressions) {
                continue;
            }

            $clickDeclinePct = $before['clicks'] > 0
                ? (($before['clicks'] - $now['clicks']) / $before['clicks']) * 100
                : 0.0;

            $drops[] = [
                'query' => $query,
                'from' => round($before['position'], 2),
                'to' => round($now['position'], 2),
                'delta' => round($delta, 2),
                'impressions' => round($before['impressions'], 0),
                'impressions_now' => round($now['impressions'], 0),
                'clicks_before' => round($before['clicks'], 2),
                'clicks_now' => round($now['clicks'], 2),
                'clicks_lost' => round(max(0.0, $before['clicks'] - $now['clicks']), 2),
                'click_decline_pct' => round(max(0.0, $clickDeclinePct), 1),
            ];
        }

        if ($drops === []) {
            return null;
        }

        // Rank by where the keyword landed, then by how far it fell: leaving
        // page one matters more than a long slide deep in the results.
        usort($drops, fn (array $a, array $b): int => [$a['to'], -$a['delta']] <=> [$b['to'], -$b['delta']]);

        $drops = array_slice($drops, 0, $topN);
        $drops = $this->flagSeasonalDrops($monitor, $site, $drops, $windowDays, $periodDays, $minImpressions);
        $worst = $drops[0];

        // Severity keys off the worst drop that is NOT explained by last year's pattern:
        // a seasonal drop never raises the level, and when every drop is seasonal the
        // finding is informational.
        $worstUnexplained = collect($drops)->first(fn (array $drop): bool => ! $drop['seasonal']);

        // A rank drop alone is WARNING; CRITICAL requires a page-one exit corroborated by a
        // significant click loss, both relative and absolute: -80 % of 12 clicks is not an incident.
        $severity = match (true) {
            $worstUnexplained === null => InsightSeverity::INFO,
            $worstUnexplained['to'] > 10 && $worstUnexplained['from'] <= 10
                && $worstUnexplained['click_decline_pct'] >= $criticalClickDeclinePct
                && $worstUnexplained['clicks_lost'] >= $criticalMinClicksLost => InsightSeverity::CRITICAL, // fell off page one
            default => InsightSeverity::WARNING,
        };

        $title = count($drops) === 1
            ? sprintf(
                'Keyword "%s" fell from position %.1f to %.1f',
                $worst['query'],
                $worst['from'],
                $worst['to'],
            )
            : sprintf(
                '%d keywords lost rank — worst: "%s" %.1f → %.1f',
                count($drops),
                $worst['query'],
                $worst['from'],
                $worst['to'],
            );

        Log::info('KeywordTrendService: keyword drops detected', [
            'monitor_id' => $monitor->id,
            'site' => $site,
            'drops' => count($drops),
        ]);

        return [
            'type' => InsightType::KEYWORD_DROP,
            'keys' => array_column($drops, 'query'),
            'attributes' => [
                'team_id' => $monitor->team_id,
                'site' => $site,
                'site_id' => $monitor->site_id,
                'monitor_id' => $monitor->id,
                'type' => InsightType::KEYWORD_DROP->value,
                'severity' => $severity->value,
                'title' => $title,
                'payload' => [
                    'window_days' => $windowDays,
                    'comparison_period_days' => $periodDays,
                    'drops' => $drops,
                ],
                // Impressions at stake on the worst keyword: what the drop is
                // costing in visibility, on the same scale as other SEO insights.
                'impact_score' => round(min(100, $worst['impressions'] / 10), 2),
                'detected_at' => now(),
            ],
        ];
    }

    /**
     * Mark the drops whose click decline merely repeats last year's seasonal pattern.
     *
     * WHY: a campsite loses clicks every autumn whatever its rank does. Comparing the
     * SAME two windows shifted back by `monitoring.seasonality.offset_days` (364 days:
     * same weekday) tells whether this year's decline is larger than usual. When
     * keyword_metrics has no capture in one of those windows, last year is read from
     * Search Console instead; without either source the drop gets `seasonal: false`.
     *
     * Last year is usable only when its baseline carried at least `$minImpressions`
     * and some clicks; the drop is seasonal when last year's click decline was
     * positive and this year's does not exceed it by more than the tolerance.
     *
     * @param  list<array<string, mixed>>  $drops
     * @return list<array<string, mixed>>
     */
    private function flagSeasonalDrops(Monitor $monitor, string $site, array $drops, int $windowDays, int $periodDays, float $minImpressions): array
    {
        $offsetDays = (int) config('monitoring.seasonality.offset_days', 364);
        $tolerancePts = (float) config('monitoring.seasonality.tolerance_pts', 15);

        $baselineStart = now()->subDays($windowDays + $offsetDays);
        $currentStart = now()->subDays($periodDays + $offsetDays);
        $currentEnd = now()->subDays($offsetDays);

        $captures = fn () => KeywordMetric::query()->where('site', $site);

        $hasHistory = $captures()->where('captured_at', '>=', $baselineStart)->where('captured_at', '<', $currentStart)->exists()
            && $captures()->where('captured_at', '>=', $currentStart)->where('captured_at', '<=', $currentEnd)->exists();

        if ($hasHistory) {
            $lastYear = $captures()
                ->whereIn('query', array_column($drops, 'query'))
                ->where('captured_at', '>=', $baselineStart)
                ->where('captured_at', '<=', $currentEnd)
                ->get()
                ->groupBy('query')
                ->map(function ($snapshots) use ($currentStart): ?array {
                    $baseline = $snapshots->filter(fn (KeywordMetric $snapshot): bool => $snapshot->captured_at->lt($currentStart));
                    $current = $snapshots->filter(fn (KeywordMetric $snapshot): bool => $snapshot->captured_at->gte($currentStart));

                    return $baseline->isEmpty() || $current->isEmpty()
                        ? null
                        : ['before' => $this->summariseWindow($baseline), 'now' => $this->summariseWindow($current)];
                })
                ->all();
        } else {
            // Only a click decline can be seasonal: do not call the API for nothing.
            $lastYear = collect($drops)->contains(fn (array $drop): bool => $drop['click_decline_pct'] > 0)
                ? $this->lastYearFromSearchConsole($monitor, $windowDays, $periodDays, $offsetDays)
                : [];
        }

        return array_map(function (array $drop) use ($lastYear, $offsetDays, $tolerancePts, $minImpressions): array {
            $drop['seasonal'] = false;

            $reference = $lastYear[$drop['query']] ?? null;

            if ($reference === null) {
                return $drop;
            }

            ['before' => $before, 'now' => $now] = $reference;

            if ($before['impressions'] < $minImpressions || $before['clicks'] <= 0) {
                return $drop;
            }

            $lastYearDeclinePct = (($before['clicks'] - $now['clicks']) / $before['clicks']) * 100;

            // No click decline this year means nothing for the season to excuse: a pure
            // rank loss with stable clicks stays a rank drop.
            if ($drop['click_decline_pct'] <= 0
                || $lastYearDeclinePct <= 0
                || $drop['click_decline_pct'] > $lastYearDeclinePct + $tolerancePts) {
                return $drop;
            }

            $drop['seasonal'] = true;
            $drop['seasonal_reference'] = [
                'click_decline_pct' => round($lastYearDeclinePct, 1),
                'impressions_before' => round($before['impressions'], 0),
                'impressions_now' => round($now['impressions'], 0),
                'offset_days' => $offsetDays,
            ];

            return $drop;
        }, $drops);
    }

    /**
     * Last year's two windows, read from Search Console (two requests at most).
     *
     * keyword_metrics windows are CAPTURE dates, and each capture describes the 28
     * days before it. The date ranges asked here are therefore shifted back by half a
     * period, so they are centred on the data those captures would have described.
     * Totals are scaled to one 28-day capture, the unit summariseWindow() returns.
     *
     * @return array<string, array{before: array{clicks: float, impressions: float}, now: array{clicks: float, impressions: float}}>
     */
    private function lastYearFromSearchConsole(Monitor $monitor, int $windowDays, int $periodDays, int $offsetDays): array
    {
        $baselineDays = $windowDays - $periodDays;
        $currentEnd = now()->subDays($offsetDays + intdiv($periodDays, 2) + 1);
        $currentStart = $currentEnd->copy()->subDays($periodDays - 1);
        $baselineEnd = $currentStart->copy()->subDay();
        $baselineStart = $baselineEnd->copy()->subDays($baselineDays - 1);

        $before = $this->kpiCollector->collectGscQueryTotals($monitor, $baselineStart, $baselineEnd);

        if ($before === null) {
            return [];
        }

        $now = $this->kpiCollector->collectGscQueryTotals($monitor, $currentStart, $currentEnd);

        if ($now === null) {
            return [];
        }

        $perCapture = fn (array $totals, int $days): array => [
            'clicks' => $totals['clicks'] * 28 / $days,
            'impressions' => $totals['impressions'] * 28 / $days,
        ];

        $lastYear = [];

        // Same rule as the stored history: a query needs data in both windows.
        foreach (array_intersect_key($before, $now) as $query => $totals) {
            $lastYear[$query] = [
                'before' => $perCapture($totals, $baselineDays),
                'now' => $perCapture($now[$query], $periodDays),
            ];
        }

        return $lastYear;
    }

    /**
     * Collapse all query/page rows in one comparison window into one signal.
     *
     * Position is weighted by impressions (the same semantics as GSC), while
     * clicks and impressions are averaged per capture so multiple ranking pages
     * and overlapping trailing-28-day captures do not inflate the volume floor.
     *
     * @param  \Illuminate\Support\Collection<int, KeywordMetric>  $snapshots
     * @return array{position: float, clicks: float, impressions: float}
     */
    private function summariseWindow(\Illuminate\Support\Collection $snapshots): array
    {
        $captures = $snapshots->groupBy(
            fn (KeywordMetric $snapshot): string => $snapshot->captured_at->toIso8601String()
        );
        $totalImpressions = (float) $snapshots->sum('impressions');
        $weightedPosition = $totalImpressions > 0
            ? (float) $snapshots->sum(
                fn (KeywordMetric $snapshot): float => (float) $snapshot->position * (float) $snapshot->impressions
            ) / $totalImpressions
            : (float) $snapshots->avg('position');

        return [
            'position' => $weightedPosition,
            'clicks' => (float) $captures->map->sum('clicks')->avg(),
            'impressions' => (float) $captures->map->sum('impressions')->avg(),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Cannibalisation
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @return array{type: InsightType, keys: list<string>, attributes: array<string, mixed>}|null
     */
    private function detectCannibalisation(Monitor $monitor, string $site): ?array
    {
        $minImpressions = (float) config('monitoring.keyword_tracking.cannibal_min_impressions', 100);
        $topN = (int) config('monitoring.keyword_tracking.cannibal_top_n', 10);
        $ignoreBestPosition = (float) config('monitoring.keyword_tracking.cannibal_ignore_best_position', 3);
        $dominantMaxPosition = (float) config('monitoring.keyword_tracking.cannibal_dominant_max_position', 10);
        $dominantShare = (float) config('monitoring.keyword_tracking.cannibal_dominant_share', 0.8);
        $othersMinPosition = (float) config('monitoring.keyword_tracking.cannibal_others_min_position', 20);
        $leaderMinGap = (float) config('monitoring.keyword_tracking.cannibal_leader_min_position_gap', 15);

        $latestAt = KeywordMetric::where('site', $site)->max('captured_at');

        if ($latestAt === null) {
            return null;
        }

        // A page competes for a query only when it ranks well enough to matter and
        // carries a real share of the query's impressions. A page with a handful of
        // impressions beyond position 30 is noise, not a competitor.
        $pageMaxPosition = (float) config('monitoring.keyword_tracking.cannibal_page_max_position', 30);
        $pageMinShare = (float) config('monitoring.keyword_tracking.cannibal_page_min_share', 0.1);

        $pages = KeywordMetric::query()
            ->toBase()
            ->select(['query', 'page', 'impressions', 'position'])
            ->selectRaw('SUM(impressions) OVER (PARTITION BY query) as query_impressions')
            ->where('site', $site)
            ->where('captured_at', $latestAt)
            ->where('query', 'not like', '%site:%');

        // Queries answered by more than one competing page in the same capture.
        // Base query builder: aggregation, not model hydration — the decimal casts would
        // otherwise be applied to raw aggregate columns.
        $rows = DB::query()
            ->fromSub($pages, 'pages')
            ->select('query')
            ->selectRaw('COUNT(DISTINCT page) as page_count')
            ->selectRaw('SUM(impressions) as impressions')
            ->selectRaw('MIN(position) as best_position')
            ->where('position', '<=', $pageMaxPosition)
            ->whereRaw('impressions >= ? * query_impressions', [$pageMinShare])
            ->groupBy('query')
            ->havingRaw('COUNT(DISTINCT page) > 1')
            ->havingRaw('MIN(position) > ?', [$ignoreBestPosition])
            ->havingRaw('SUM(impressions) >= ?', [$minImpressions])
            // A clear winner is not cannibalisation: the best page ranks in the top
            // results AND either carries most of the query's impressions or every other
            // page is far behind (redirected leftovers, unrelated local pages).
            ->havingRaw(
                'NOT (MIN(position) <= ? AND ((array_agg(impressions ORDER BY position ASC))[1] >= ? * SUM(impressions) OR COALESCE((array_agg(position ORDER BY position ASC))[2], 0) > ?))',
                [$dominantMaxPosition, $dominantShare, $othersMinPosition]
            )
            // A leader far ahead of every other page is not cannibalisation either,
            // wherever it ranks: Google already chose a page, the rest are leftovers.
            ->havingRaw(
                'NOT (COALESCE((array_agg(position ORDER BY position ASC))[2], 0) >= MIN(position) + ?)',
                [$leaderMinGap]
            )
            ->orderByDesc('impressions')
            ->get();

        // The handover filter runs BEFORE the top-N cut so that the remaining
        // flagged queries still fill the list.
        $rows = $this->withoutHandovers($rows, $site, (string) $latestAt)->take($topN)->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $findings = $rows->map(fn ($row): array => [
            'query' => $row->query,
            'pages' => (int) $row->page_count,
            'impressions' => round((float) $row->impressions, 0),
            'best_position' => round((float) $row->best_position, 2),
        ])->all();

        $worst = $findings[0];

        Log::info('KeywordTrendService: cannibalisation detected', [
            'monitor_id' => $monitor->id,
            'site' => $site,
            'queries' => count($findings),
        ]);

        return [
            'type' => InsightType::KEYWORD_CANNIBALISATION,
            'keys' => [self::CANNIBALISATION_KEY],
            'attributes' => [
                'team_id' => $monitor->team_id,
                'site' => $site,
                'site_id' => $monitor->site_id,
                'monitor_id' => $monitor->id,
                'type' => InsightType::KEYWORD_CANNIBALISATION->value,
                // Never CRITICAL: this is a structural content issue to schedule,
                // not an incident to page anyone about.
                'severity' => InsightSeverity::WARNING->value,
                'title' => sprintf(
                    '%d keyword(s) served by multiple pages — worst: "%s" across %d pages',
                    count($findings),
                    $worst['query'],
                    $worst['pages'],
                ),
                'payload' => [
                    'captured_at' => $latestAt,
                    'findings' => $findings,
                ],
                'impact_score' => round(min(100, $worst['impressions'] / 10), 2),
                'detected_at' => now(),
            ],
        ];
    }

    /**
     * Drop candidate queries that are a page handover in progress.
     *
     * Each capture aggregates the trailing 28 days of GSC data, so when Google
     * swaps one page for another the window holds both the before and the after
     * for about four weeks, although only one page is served on any given day.
     * A handover shows up as the current leader having gained a lot of share
     * since a capture taken `cannibal_handover_lookback_days` ago. A stable split
     * keeps its share and stays flagged; a page that loses share is not the leader.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows  Candidate rows (query column).
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function withoutHandovers(\Illuminate\Support\Collection $rows, string $site, string $latestAt): \Illuminate\Support\Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $lookbackDays = (int) config('monitoring.keyword_tracking.cannibal_handover_lookback_days', 14);
        $minShareGain = (float) config('monitoring.keyword_tracking.cannibal_handover_min_share_gain', 0.25);

        $referenceAt = KeywordMetric::where('site', $site)
            ->where('captured_at', '<=', Carbon::parse($latestAt)->subDays($lookbackDays))
            ->max('captured_at');

        // Too little history to tell a handover from a split: keep everything.
        if ($referenceAt === null) {
            return $rows;
        }

        $queries = $rows->pluck('query')->all();

        $latest = $this->impressionsByQueryAndPage($site, $latestAt, $queries);
        $reference = $this->impressionsByQueryAndPage($site, (string) $referenceAt, $queries);

        return $rows->reject(function ($row) use ($latest, $reference, $minShareGain): bool {
            $current = $latest[$row->query] ?? [];

            if ($current === []) {
                return false;
            }

            // Leader of the latest capture; ties resolved by page for determinism.
            ksort($current);
            $leaderPage = (string) array_search(max($current), $current, true);

            $currentShare = $current[$leaderPage] / array_sum($current);

            $previous = $reference[$row->query] ?? [];

            // Absent from the reference capture (new query, or cut by the capture's row
            // limit): no baseline, so no handover can be proven. Same as no reference.
            if ($previous === []) {
                return false;
            }

            $previousTotal = array_sum($previous);
            $previousShare = $previousTotal > 0 ? ($previous[$leaderPage] ?? 0.0) / $previousTotal : 0.0;

            return $currentShare - $previousShare >= $minShareGain;
        })->values();
    }

    /**
     * Impressions per page for the given queries in one capture, in one query.
     *
     * @param  array<int, string>  $queries
     * @return array<string, array<string, float>> query => page => impressions
     */
    private function impressionsByQueryAndPage(string $site, string $capturedAt, array $queries): array
    {
        $map = [];

        KeywordMetric::query()
            ->toBase()
            ->select(['query', 'page', 'impressions'])
            ->where('site', $site)
            ->where('captured_at', $capturedAt)
            ->whereIn('query', $queries)
            ->get()
            ->each(function ($row) use (&$map): void {
                $map[$row->query][$row->page] = ($map[$row->query][$row->page] ?? 0.0) + (float) $row->impressions;
            });

        return $map;
    }
}
