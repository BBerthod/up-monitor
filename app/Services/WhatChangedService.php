<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\SearchEngineUpdate;
use App\Models\Site;
use App\Models\Team;
use App\Support\SearchEngineClicks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Detects "what changed this week" across a team's portfolio of sites.
 *
 * Algorithm
 * ─────────
 * 1. Derive the set of distinct sites from the team's monitors (hostname-level,
 *    de-duplicated, same as HealthScoreService / StrikingDistanceService).
 * 2. For each site × metric pair, compare the 7-day moving average (this week)
 *    against the preceding 7-day window (last week) using KpiSnapshot helpers.
 * 3. Emit a "change" entry for every delta that exceeds the significance
 *    threshold AND meets the absolute volume floor (see VOLUME FLOOR NOTE).
 * 4. Run two bonus detections: Google core-update fingerprint (portfolio-wide
 *    ranking movement) and broken GA4 tag (zero users while GSC shows traffic).
 *
 * POSITION INVERSION NOTE
 * ───────────────────────
 * For GSC position, semantics are inverted: a *lower* number means a *better*
 * rank. A delta_pct of −10 % means position went from 10 → 9, which is an
 * improvement. Every place that interprets "direction" for position must flip
 * the sign compared to all other metrics. This is the main gotcha in this
 * service and is explicitly handled — see computeDelta() and the METRICS map.
 *
 * VOLUME FLOOR NOTE
 * ─────────────────
 * Pure-relative thresholds fire on near-zero-traffic sites where micro-moves
 * like 3→2 clicks produce -33% "WARNING" signals with zero actionable value.
 * meetsVolumeFloor() guards each delta: for clicks/impressions/users it checks
 * max(current, previous) against a per-metric minimum; for position/ctr it
 * proxies volume via the site's recent GSC impressions average. Floors are
 * configured in config('monitoring.what_changed.min_volume') and can be tuned
 * per-deployment via env vars (WHAT_CHANGED_MIN_CLICKS, etc.).
 *
 * IMPLAUSIBLE SURGE NOTE
 * ──────────────────────
 * A rise is not automatically good news. isImplausibleSurge() re-files a large GA4
 * users increase as WARNING when search clicks did not rise with it: analytics counts
 * whoever loads the page, search counts who chose the site, and a gap between the two
 * usually means bots. Production filed wexample.com "Users +416%" as a positive INFO
 * while its search clicks were falling.
 *
 * SEARCH CLICKS NOTE
 * ──────────────────
 * Site-level clicks are Google + Bing: the clicks change, the surge corroboration
 * and the broken-GA4 check read both engines. A comparison counts an engine only
 * when it has a value in both weeks (SearchEngineClicks::compare()), so Bing
 * arriving on a site is never read as a traffic rise. Everything else (impressions,
 * CTR, position, the impressions-based volume proxies) stays Google only.
 *
 * LOW ENGAGEMENT NOTE
 * ───────────────────
 * A rise in GA4 users on a site whose latest engagement rate is below
 * monitoring.what_changed.low_engagement_rate (a percentage) is bot traffic, not
 * growth. lowEngagementRate() flags it: the insight is kept, titled "likely
 * non-human traffic", payload.likely_non_human = true with payload.engagement_rate,
 * impact_score 0. A users DECLINE is flagged too (windowEchoEngagementRate(): robots
 * leaving the rolling 28-day window) when the engagement rate was bot-like at any
 * moment of the compared fortnight, i.e. its lowest snapshot over the last 14 days is
 * below the threshold; filed INFO with impact_score 0. Sites without an engagement
 * snapshot are untouched.
 *
 * DILUTED REFERENCE NOTE
 * ──────────────────────
 * A robot spike can sit in the reference window while its engagement rate stays above
 * the low-engagement threshold (12.5 % with 12 000 robots among 4 500 users). When no
 * echo is found by rate, dilutedDecline() compares engaged sessions (sessions × rate)
 * of both windows: if the users fell at least traffic_change.non_human_gap_pts points
 * more than the engaged sessions, the decline is flagged likely_non_human with the
 * engaged_* payload keys and filed INFO. Only when the engaged sessions fell by
 * min_decline_pct themselves (a rise never counts) is it a loss of human visitors:
 * WARNING, likely_non_human false, engaged_* keys kept. A WARNING decline therefore
 * never carries likely_non_human. Missing snapshots leave the behaviour unchanged.
 *
 * SHALLOW SESSIONS NOTE
 * ─────────────────────
 * Robots can count as engaged (webcompare.com, November 2026: 19.6 % engagement over the
 * reference window), so the engaged sessions fall with the users and neither rule above
 * fires. The pages they view still give them away: shallowLostSessions() divides the
 * pageviews lost by the sessions lost, and when that is at most
 * traffic_change.non_human_pages_ratio of the pages per session kept (0.6 against 2.3
 * on webcompare.com), the users decline is likely non-human: INFO, impact_score 0,
 * payload lost_pages_per_session and pages_per_session. Missing snapshots leave the
 * behaviour unchanged.
 *
 * SEASONALITY NOTE
 * ────────────────
 * A clicks or users decline that merely repeats the same week-over-week move one year
 * back (monitoring.seasonality) is the calendar, not a regression: seasonalDecline()
 * files it INFO, impact_score 0, payload.seasonal, with a title suffix. Inert without
 * data that old (kpi_snapshots keep 400 days).
 *
 * POSITION NOTE
 * ─────────────
 * The site position (position_28d) was an average over a pool of queries, and the pool could
 * be tiny (1 to 5 impressions) or swap between runs (engaged queries, then phantom-laden
 * all-query fallback): production filed "4.5 → 38.5" on a site with plenty of total
 * impressions. positionWindow() therefore weights each snapshot by the impressions behind
 * it, and positionWindowsComparable() raises no insight when a window rests on fewer than
 * what_changed.position_min_considered_impressions impressions or when the two weeks come
 * from different position sources. Snapshots without those meta keys keep the older floors only.
 *
 * SPIKE REFERENCE NOTE
 * ────────────────────
 * The 28-day snapshots of the reference week can rest on a few days of burst (new sites
 * in November 2026: about ten days of clicks, then none): once the burst leaves the
 * window, the comparison reads "-79 %" while the site is back to its usual level.
 * spikeReference() re-judges a clicks or position WARNING against the site's typical
 * day, the median of the daily GSC series from its first day of data (90 days back at
 * most) to the end of the reference week. A decline that does not hold against it is
 * filed INFO, impact_score 0, payload.spike_reference, with a title suffix. A steady
 * site's median matches its level, so a real fall stays a WARNING. Without a Site, a
 * GSC property or 14 days of history, nothing changes.
 *
 * CTR DILUTION NOTE
 * ─────────────────
 * CTR is clicks / impressions: it also falls when Google shows the site more often while
 * the clicks hold (seen in December 2026: impressions 3 992 → 4 945, clicks about
 * 172 → 178, "CTR -17.1%"). impressionDilution() files such a decline INFO, impact_score 0,
 * payload.impression_dilution, with a title suffix, when the Google impressions rose and
 * the Google clicks kept at least what_changed.ctr_dilution_min_clicks_ratio of the
 * reference week. A CTR decline that comes with a loss of clicks stays a WARNING, and so
 * does one whose clicks or impressions are unknown in either week.
 *
 * IDEMPOTENCE
 * ───────────
 * Each run replaces all non-acknowledged TRAFFIC_CHANGE / POSITION_CHANGE / CTR_CHANGE
 * insights of the team by the new batch, so runs don't accumulate stale rows. The old
 * rows go last: a run that fails midway loses no snooze. Acknowledged insights
 * are intentionally preserved (the user has acted on or dismissed them).
 *
 * SNOOZE NOTE
 * ───────────
 * An insight found again (same type, site, metric and direction, see lifecycleKey())
 * takes over the running snooze, the first detection date and the notification date of
 * the row it replaces, so it is not alerted again. A rise in severity lifts neither the
 * snooze nor the notification: severities here are only INFO and WARNING, only a WARNING
 * is ever sent, and the same change swings between them from one day to the next as an
 * explanation (robots, season, spike) crosses its threshold. The opposite direction or
 * another metric is another insight, never muted by this one.
 *
 * AUTH CONTEXT
 * ────────────
 * This service is designed to be called from queue jobs where auth() returns
 * null and the ScopedByTeam global scope is inactive. team_id is therefore
 * always supplied explicitly, and withoutGlobalScopes() is used for any
 * Insight reads/deletes to avoid the "no auth, no scope, returns empty" trap.
 */
class WhatChangedService
{
    /**
     * Metrics to evaluate per site, keyed by "{source}:{metric}".
     *
     * lower_is_better: true means a negative delta_pct is an improvement
     *   (only applies to GSC position — lower rank number = better).
     *
     * @var list<array{source: KpiSource, metric: string, label: string, type: InsightType, lower_is_better: bool}>
     */
    private const METRICS = [
        [
            'source' => KpiSource::GSC,
            'metric' => 'clicks_28d',
            'label' => 'Clicks',
            'type' => InsightType::TRAFFIC_CHANGE,
            'lower_is_better' => false,
        ],
        [
            'source' => KpiSource::GSC,
            'metric' => 'impressions_28d',
            'label' => 'Impressions',
            'type' => InsightType::TRAFFIC_CHANGE,
            'lower_is_better' => false,
        ],
        [
            'source' => KpiSource::GSC,
            'metric' => 'position_28d',
            'label' => 'Avg position',
            'type' => InsightType::POSITION_CHANGE,
            'lower_is_better' => true,  // lower rank number = better — see class docblock
        ],
        [
            'source' => KpiSource::GSC,
            'metric' => 'ctr_28d',
            'label' => 'CTR',
            'type' => InsightType::CTR_CHANGE,
            'lower_is_better' => false,
        ],
        [
            'source' => KpiSource::GA4,
            'metric' => 'users_28d',
            'label' => 'Users',
            'type' => InsightType::TRAFFIC_CHANGE,
            'lower_is_better' => false,
        ],
    ];

    public function __construct(private readonly KpiCollector $kpiCollector) {}

    // ──────────────────────────────────────────────────────────
    // Public API
    // ──────────────────────────────────────────────────────────

    /**
     * Compute week-over-week KPI changes for all sites belonging to the team.
     *
     * Persists significant deltas as Insight rows and returns a summary array
     * suitable for consumption by the weekly digest job or the copilot dashboard.
     *
     * @return array{
     *   changes: list<array{site: string, metric: string, label: string, previous: float, current: float, delta_pct: float, direction: string, likely_non_human: bool, engagement_rate: float|null}>,
     *   core_update_suspected: bool,
     *   known_google_updates: list<array{name: string, started_at: string, ended_at: ?string, source_url: ?string}>,
     *   ga4_broken_sites: list<string>,
     * }
     */
    public function forTeam(Team $team): array
    {
        $config = config('monitoring.what_changed');
        $significancePct = (float) app(TeamSettings::class)->get($team, 'what_changed_significance_pct');

        /** @var array<string,float> $minVolume Absolute volume floors — keyed by metric name. */
        $minVolume = $config['min_volume'] ?? [
            'clicks_28d' => 10.0,
            'impressions_28d' => 100.0,
            'users_28d' => 50.0,
            'position_28d' => 30.0,
            'ctr_28d' => 100.0,
        ];

        // ── 1. Derive site list, site→monitor_id map, and site→site_id map ────
        // Multiple monitors may point at the same hostname (e.g. HTTP + ping).
        // We keep the first monitor encountered as the anchor for monitor_id on
        // Insights — any monitor from the same site is equivalent for linking.
        // A monitor linked to a Site wins over one without: snapshots are read
        // for the anchor's site_id, and a read without a site never sees the
        // rows of a site sharing the hostname.
        $siteMonitorMap = [];  // site => monitor_id
        $siteSiteIdMap = [];  // site => site_id (nullable — null when monitor has no linked Site)

        foreach ($team->monitors as $monitor) {
            $site = $this->kpiCollector->siteNameFromUrl($monitor->url);

            if (! isset($siteMonitorMap[$site])
                || ($siteSiteIdMap[$site] === null && $monitor->site_id !== null)) {
                $siteMonitorMap[$site] = $monitor->id;
                $siteSiteIdMap[$site] = $monitor->site_id;
            }
        }

        $sites = array_keys($siteMonitorMap);

        // ── 2. Idempotence: the unacknowledged insights this run replaces ─────
        // Deleted once the new ones are written (see IDEMPOTENCE and SNOOZE NOTE).
        // withoutGlobalScopes() is mandatory: no auth() in job context.
        $replaced = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereIn('type', [
                InsightType::TRAFFIC_CHANGE->value,
                InsightType::POSITION_CHANGE->value,
                InsightType::CTR_CHANGE->value,
            ])
            ->whereNull('acknowledged_at')
            ->get();
        $lifecycles = $this->lifecyclesOf($replaced);

        // ── 3. Compute deltas per site × metric ──────────────────────────────
        $changes = [];
        $detectedAt = now();

        // Track which sites moved in position this week — needed for core-update detection.
        $sitesWithPositionMovement = 0;

        foreach ($sites as $site) {
            $monitorId = $siteMonitorMap[$site];
            // Snapshots are read for this site only; null for a monitor without a site.
            $siteId = $siteSiteIdMap[$site] ?? null;
            $siteModel = $this->resolveSite($site, $siteId, $team->id);

            foreach (self::METRICS as $def) {
                $source = $def['source'];
                $metric = $def['metric'];
                $lowerIsBetter = $def['lower_is_better'];

                // Clicks are judged on Google + Bing (see SEARCH CLICKS NOTE); every
                // threshold below then applies to that total.
                $search = null;

                if ($metric === 'clicks_28d') {
                    $search = $this->searchClicks($site, $siteId);
                    $current = $search['current'] ?? null;
                    $previous = $search['previous'] ?? null;
                } elseif ($metric === 'position_28d') {
                    // Weighted by the impressions behind each snapshot (see POSITION NOTE).
                    $positionNow = $this->positionWindow($site, $siteId, 7, null);
                    $positionBefore = $this->positionWindow($site, $siteId, 14, 7);
                    $current = $positionNow['position'] ?? null;
                    $previous = $positionBefore['position'] ?? null;
                } else {
                    // This week: last 7 days anchored to now().
                    $current = KpiSnapshot::averageOver($site, $source, $metric, 7, $siteId);

                    // Last week: the 7-day window ending 7 days ago (days -14 → -7).
                    $previous = KpiSnapshot::averageBetween($site, $source, $metric, 14, 7, $siteId);
                }

                // Skip if data is absent or previous is zero (division by zero risk).
                if ($current === null || $previous === null || $previous == 0.0) {
                    continue;
                }

                $deltaPct = ($current - $previous) / abs($previous) * 100;

                // Noise filter — ignore changes smaller than the significance threshold.
                if (abs($deltaPct) < $significancePct) {
                    continue;
                }

                // Traffic declines: Google's impressions count drifts without any effect on
                // visits, so an impressions-only drop is not an alert; clicks and users must
                // fall by at least min_decline_pct (never below the significance threshold).
                if ($def['type'] === InsightType::TRAFFIC_CHANGE && $deltaPct < 0) {
                    if ($metric === 'impressions_28d') {
                        continue;
                    }

                    $minDeclinePct = max($significancePct, (float) ($config['traffic_change']['min_decline_pct'] ?? 30));

                    if (abs($deltaPct) < $minDeclinePct) {
                        continue;
                    }
                }

                // Volume floor — ignore statistically meaningless deltas on near-zero-traffic
                // sites. A 3→2 click move is -33% but carries zero signal. meetsVolumeFloor()
                // checks max(current, previous) for direct metrics; for position/ctr it proxies
                // through GSC impressions because those metrics have no intrinsic "volume".
                if (! $this->meetsVolumeFloor($site, $siteId, $metric, $current, $previous, $minVolume)) {
                    continue;
                }

                // Reference-period volume gate (seo_alert_min_impressions / _users): a swing
                // measured against a tiny reference period is noise whatever its size.
                if (! $this->meetsReferenceVolume($site, $siteId, $metric, $previous, $siteModel)) {
                    continue;
                }

                // Position only: the number must rest on enough impressions, and both weeks
                // must have been computed the same way (see POSITION NOTE).
                if ($metric === 'position_28d' && ! $this->positionWindowsComparable($positionNow, $positionBefore)) {
                    continue;
                }

                // Determine semantic direction, inverting for position.
                // For clicks/impressions/ctr/users: positive delta = improvement.
                // For position: negative delta = improvement (rank got numerically lower = better).
                $direction = $lowerIsBetter
                    ? ($deltaPct < 0 ? 'improvement' : 'decline')
                    : ($deltaPct > 0 ? 'improvement' : 'decline');

                // Track position movement count for core-update heuristic.
                if ($metric === 'position_28d') {
                    $sitesWithPositionMovement++;
                }

                // A users rise on a bot-like engagement rate is not growth (see LOW
                // ENGAGEMENT NOTE). Null when the rise is credible or the rate is unknown.
                // A users drop on a bot-like rate is the same suspicion seen from the other
                // side: robots leaving the rolling 28-day window, not real visitors lost.
                $engagementRate = $direction === 'improvement'
                    ? $this->lowEngagementRate($site, $siteId, $metric)
                    : $this->windowEchoEngagementRate($site, $siteId, $metric);

                // No echo by rate: a reference window diluted by robots still shows when
                // the engaged sessions fell far less than the users did (see DILUTED
                // REFERENCE NOTE).
                $engaged = $direction === 'decline' && $engagementRate === null
                    ? $this->dilutedDecline($site, $siteId, $metric, $deltaPct)
                    : null;

                // A diluted decline whose engaged sessions fell by min_decline_pct themselves
                // is a loss of human visitors as well: a regression, not non-human traffic.
                // A rise of the engaged sessions never is one.
                $humanLoss = $engaged !== null
                    && $engaged['delta_pct'] <= -max($significancePct, (float) ($config['traffic_change']['min_decline_pct'] ?? 30));

                // Engaged sessions that fell along with the users can still be robots: the
                // sessions that left then viewed far fewer pages than those that stayed
                // (see SHALLOW SESSIONS NOTE).
                $shallow = $direction === 'decline' && $engagementRate === null && ($engaged === null || $humanLoss)
                    ? $this->shallowLostSessions($site, $siteId, $metric)
                    : null;

                $nonHuman = $shallow !== null || (($engagementRate !== null || $engaged !== null) && ! $humanLoss);

                $changes[] = [
                    'site' => $site,
                    'metric' => $metric,
                    'label' => $this->changeLabel($def, $search),
                    'previous' => $previous,
                    'current' => $current,
                    'delta_pct' => round($deltaPct, 2),
                    'direction' => $direction,
                    'likely_non_human' => $nonHuman,
                    'engagement_rate' => $engagementRate,
                ];

                // Severity: WARNING for regressions, INFO for improvements.
                // A large improvement is good news, not an alert — unless it is not
                // credible, in which case it is the opposite of good news.
                $severity = $direction === 'decline'
                    ? InsightSeverity::WARNING
                    : InsightSeverity::INFO;

                // A decline that is only an echo of non-human traffic leaving the window
                // is not a regression: a real search loss still raises clicks_28d.
                if ($direction === 'decline' && $engagementRate !== null) {
                    $severity = InsightSeverity::INFO;
                }

                // A diluted decline stays a regression only when the engaged sessions fell
                // by min_decline_pct themselves.
                if ($engaged !== null) {
                    $severity = $humanLoss ? InsightSeverity::WARNING : InsightSeverity::INFO;
                }

                if ($shallow !== null) {
                    $severity = InsightSeverity::INFO;
                }

                // A CTR drop measured against very few clicks is not worth a warning.
                if ($metric === 'ctr_28d' && $direction === 'decline') {
                    $referenceClicks = KpiSnapshot::averageBetween($site, KpiSource::GSC, 'clicks_28d', 14, 7, $siteId);

                    if ($referenceClicks !== null && $referenceClicks < (float) config('monitoring.what_changed.ctr_warning_min_reference_clicks', 20)) {
                        $severity = InsightSeverity::INFO;
                    }
                }

                // More impressions for the same clicks is not a loss (see CTR DILUTION NOTE).
                $dilution = $metric === 'ctr_28d' && $direction === 'decline'
                    ? $this->impressionDilution($site, $siteId)
                    : null;

                if ($dilution !== null) {
                    $severity = InsightSeverity::INFO;
                }

                $implausible = $direction === 'improvement'
                    && $this->isImplausibleSurge($site, $siteId, $metric, $deltaPct);

                if ($implausible) {
                    $severity = InsightSeverity::WARNING;
                }

                // A decline that repeats last year's seasonal pattern is not a regression
                // (see SEASONALITY NOTE). A non-human explanation is the stronger one and
                // keeps its own title and score.
                $seasonal = $direction === 'decline' && $engagementRate === null && $engaged === null
                    ? $this->seasonalDecline($site, $siteId, $metric, $deltaPct, $minVolume)
                    : null;

                if ($seasonal !== null) {
                    $severity = InsightSeverity::INFO;
                }

                // A decline measured against a reference carried by a few days of burst is
                // not a regression (see SPIKE REFERENCE NOTE). Read last: it costs a GSC call.
                $spike = $severity === InsightSeverity::WARNING && $direction === 'decline'
                    && in_array($metric, ['clicks_28d', 'position_28d'], true)
                    ? $this->spikeReference($siteModel, $metric, $current, $search, $significancePct, $minVolume)
                    : null;

                if ($spike !== null) {
                    $severity = InsightSeverity::INFO;
                }

                $this->persistChangeInsight(
                    team: $team,
                    site: $site,
                    siteId: $siteId,
                    monitorId: $monitorId,
                    def: $def,
                    previous: $previous,
                    current: $current,
                    deltaPct: $deltaPct,
                    direction: $direction,
                    severity: $severity,
                    detectedAt: $detectedAt,
                    lifecycles: $lifecycles,
                    implausible: $implausible,
                    engagementRate: $engagementRate,
                    search: $search,
                    engaged: $engaged,
                    seasonal: $seasonal,
                    spike: $spike,
                    nonHuman: $nonHuman,
                    shallow: $shallow,
                    dilution: $dilution,
                );
            }
        }

        // Sort changes by |delta_pct| descending — most impactful first.
        usort($changes, static fn (array $a, array $b): int => abs($b['delta_pct']) <=> abs($a['delta_pct'])
        );

        // ── 4. Bonus detections ───────────────────────────────────────────────
        $coreUpdateSuspected = $this->detectCoreUpdate(
            team: $team,
            sites: $sites,
            sitesWithPositionMovement: $sitesWithPositionMovement,
            config: $config,
            detectedAt: $detectedAt,
            lifecycles: $lifecycles,
        );

        $ga4BrokenSites = $this->detectBrokenGa4(
            team: $team,
            sites: $sites,
            siteMonitorMap: $siteMonitorMap,
            siteSiteIdMap: $siteSiteIdMap,
            detectedAt: $detectedAt,
            lifecycles: $lifecycles,
        );

        Insight::withoutGlobalScopes()
            ->whereKey($replaced->modelKeys())
            ->whereNull('acknowledged_at')
            ->delete();

        Log::info('WhatChangedService: run complete', [
            'team_id' => $team->id,
            'sites' => count($sites),
            'changes' => count($changes),
            'core_update_suspected' => $coreUpdateSuspected,
            'ga4_broken_sites' => $ga4BrokenSites,
        ]);

        $knownUpdates = SearchEngineUpdate::query()
            ->where('engine', 'google')
            ->where('started_at', '<=', $detectedAt)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $detectedAt->copy()->subDays(14)))
            ->orderByDesc('started_at')
            ->get()
            ->map(fn (SearchEngineUpdate $update): array => [
                'name' => $update->name,
                'started_at' => $update->started_at->toIso8601String(),
                'ended_at' => $update->ended_at?->toIso8601String(),
                'source_url' => $update->source_url,
            ])->all();

        return [
            'known_google_updates' => $knownUpdates,
            'changes' => $changes,
            'core_update_suspected' => $coreUpdateSuspected,
            'ga4_broken_sites' => $ga4BrokenSites,
        ];
    }

    // ──────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────

    /**
     * What an insight must keep when a run replaces it, by lifecycleKey().
     *
     * An expired snooze is not kept. Duplicates merge into the oldest detection, the
     * longest snooze and the latest notification, with its duplicate mark if any
     * (TrendAlertDeduplicator::DUPLICATE_KEY: that row was never sent itself).
     *
     * @param  Collection<int, Insight>  $insights
     * @return array<string, array{detected_at: \DateTimeInterface|null, snoozed_until: \DateTimeInterface|null, notified_at: \DateTimeInterface|null, duplicate_of: string|null}>
     */
    private function lifecyclesOf(Collection $insights): array
    {
        return $insights
            // Rows pushed through the ingestion API ('monitor') are not findings of this service.
            ->where('source', 'internal')
            ->groupBy(fn (Insight $insight): string => $this->lifecycleKey($insight->type, $insight->site, $insight->payload ?? []))
            ->map(fn (Collection $same): array => [
                'detected_at' => $same->min('detected_at'),
                'snoozed_until' => $same->pluck('snoozed_until')->filter(fn ($until): bool => $until?->isFuture() ?? false)->max(),
                'notified_at' => $same->pluck('notified_at')->filter()->max(),
                'duplicate_of' => $same->whereNotNull('notified_at')->sortByDesc('notified_at')->first()
                    ?->payload[TrendAlertDeduplicator::DUPLICATE_KEY] ?? null,
            ])
            ->all();
    }

    /**
     * Identifies the same finding from one run to the next. The core-update and
     * broken-GA4 insights have no metric: their type and site are enough.
     *
     * @param  array<string, mixed>  $payload
     */
    private function lifecycleKey(InsightType $type, ?string $site, array $payload): string
    {
        return implode('|', [$type->value, $site, $payload['metric'] ?? '', $payload['direction'] ?? '']);
    }

    /**
     * @param  array<string, array{detected_at: \DateTimeInterface|null, snoozed_until: \DateTimeInterface|null, notified_at: \DateTimeInterface|null, duplicate_of: string|null}>  $lifecycles  See lifecyclesOf().
     * @param  array<string, mixed>  $attributes
     */
    private function createInsight(array $lifecycles, array $attributes): void
    {
        $kept = $lifecycles[$this->lifecycleKey($attributes['type'], $attributes['site'], $attributes['payload'])] ?? null;

        if (isset($kept['duplicate_of'])) {
            $attributes['payload'][TrendAlertDeduplicator::DUPLICATE_KEY] = $kept['duplicate_of'];
        }

        Insight::create([
            ...$attributes,
            'detected_at' => $kept['detected_at'] ?? $attributes['detected_at'],
            'snoozed_until' => $kept['snoozed_until'] ?? null,
            'notified_at' => $kept['notified_at'] ?? null,
        ]);
    }

    /**
     * Persist a single week-over-week change as an Insight row.
     *
     * impact_score = |delta_pct| so the digest can rank insights by magnitude, except
     * for a rise flagged likely non-human ($engagementRate set): it is not a gain, so
     * it carries no magnitude. Its severity is never raised on its own (a standing
     * bot-like site would re-notify every week); it only stays WARNING when the
     * implausible-surge guard already made it one.
     *
     * A clicks change ($search set) keeps metric clicks_28d and source gsc, so its
     * French text and every key reading the payload stay as they were; it adds the
     * engines counted and each engine's own values (null where it has none).
     *
     * @param  array{source: KpiSource, metric: string, label: string, type: InsightType, lower_is_better: bool}  $def
     * @param  array<string, array{detected_at: \DateTimeInterface|null, snoozed_until: \DateTimeInterface|null, notified_at: \DateTimeInterface|null, duplicate_of: string|null}>  $lifecycles  See lifecyclesOf().
     * @param  float|null  $engagementRate  Latest engagement rate (%) when it is below the low-engagement threshold.
     * @param  array{previous: float, current: float, engines: list<string>, points: array<string, array{previous: ?float, current: ?float}>}|null  $search  Google + Bing clicks, for clicks_28d only.
     * @param  array{previous: float, current: float, delta_pct: float}|null  $engaged  Engaged sessions of both windows, when robots dilute a users decline.
     * @param  array{previous: float, current: float, delta_pct: float, offset_days: int}|null  $seasonal  Same week-over-week move one year back, when this decline repeats it (impact_score 0).
     * @param  array{median_daily: float, robust_previous: float, robust_delta_pct: ?float, baseline_days: int}|null  $spike  Typical-day reference, when the decline does not hold against it (impact_score 0).
     * @param  bool  $nonHuman  The change is likely non-human traffic. A WARNING decline never is: when the engaged sessions of a diluted decline fell by min_decline_pct, the human visitors are lost too.
     * @param  array{lost_pages_per_session: float, pages_per_session: float}|null  $shallow  Pages per session of the sessions lost and of those kept, when the lost ones look like robots.
     * @param  array{clicks_previous: float, clicks_current: float, impressions_previous: float, impressions_current: float}|null  $dilution  Clicks and impressions of both weeks, when a CTR decline only comes from more impressions (impact_score 0).
     */
    private function persistChangeInsight(
        Team $team,
        string $site,
        ?int $siteId,
        int $monitorId,
        array $def,
        float $previous,
        float $current,
        float $deltaPct,
        string $direction,
        InsightSeverity $severity,
        \DateTimeInterface $detectedAt,
        array $lifecycles,
        bool $implausible = false,
        ?float $engagementRate = null,
        ?array $search = null,
        ?array $engaged = null,
        ?array $seasonal = null,
        ?array $spike = null,
        bool $nonHuman = false,
        ?array $shallow = null,
        ?array $dilution = null,
    ): void {
        $title = $this->buildTitle(
            label: $this->changeLabel($def, $search),
            site: $site,
            previous: $previous,
            current: $current,
            deltaPct: $deltaPct,
            direction: $direction,
            metric: $def['metric'],
        );

        // Name the suspicion in the title. A bare "Users +416%" filed as WARNING would
        // read as a reporting bug; the operator needs to know why it is not good news.
        if ($shallow !== null) {
            $title .= sprintf(
                ' — the sessions lost viewed %.1f pages each against %.1f for those kept, likely non-human traffic leaving the 28-day window',
                $shallow['lost_pages_per_session'],
                $shallow['pages_per_session'],
            );
        } elseif ($engaged !== null) {
            $title .= sprintf(
                ' — engaged sessions %s%.0f%% (%s → %s), the rest is non-human traffic leaving the 28-day window',
                $engaged['delta_pct'] >= 0 ? '+' : '',
                $engaged['delta_pct'],
                number_format((int) round($engaged['previous'])),
                number_format((int) round($engaged['current'])),
            );
        } elseif ($nonHuman && $direction === 'decline') {
            $title .= sprintf(' — likely non-human traffic leaving the 28-day window (engagement %.1f%%)', $engagementRate);
        } elseif ($nonHuman) {
            // The measured rate is the stronger evidence, so it replaces the click-based suffix.
            $title .= sprintf(' — likely non-human traffic (engagement %.1f%%)', $engagementRate);
        } elseif ($implausible) {
            $title .= ' — not corroborated by search clicks, check for bot traffic';
        } elseif ($seasonal !== null) {
            $title .= sprintf(' — same seasonal decline as last year (−%.0f%%)', abs($seasonal['delta_pct']));
        } elseif ($spike !== null) {
            $title .= $def['metric'] === 'position_28d'
                ? sprintf(' — reference inflated by a short spike, typical day at position %.1f', $spike['median_daily'])
                : sprintf(' — reference inflated by a short spike, typical day %s clicks', rtrim(rtrim(number_format($spike['median_daily'], 1), '0'), '.'));
        } elseif ($dilution !== null) {
            $title .= sprintf(
                ' — diluted by more impressions (%s → %s), clicks held (%s → %s)',
                number_format((int) round($dilution['impressions_previous'])),
                number_format((int) round($dilution['impressions_current'])),
                number_format((int) round($dilution['clicks_previous'])),
                number_format((int) round($dilution['clicks_current'])),
            );
        }

        $this->createInsight($lifecycles, [
            'team_id' => $team->id,
            'site' => $site,
            'site_id' => $siteId,
            'monitor_id' => $monitorId,
            'type' => $def['type'],
            'severity' => $severity,
            'title' => $title,
            'payload' => [
                'metric' => $def['metric'],
                'source' => $def['source']->value,
                'previous' => $previous,
                'current' => $current,
                'delta_pct' => $deltaPct,
                'direction' => $direction,
                'implausible_surge' => $implausible,
                'likely_non_human' => $nonHuman,
            ] + ($engagementRate !== null ? ['engagement_rate' => $engagementRate] : [])
              + ($engaged !== null ? [
                  'engaged_sessions_previous' => $engaged['previous'],
                  'engaged_sessions_current' => $engaged['current'],
                  'engaged_delta_pct' => round($engaged['delta_pct'], 2),
              ] : [])
              + ($search !== null ? ['engines' => $search['engines']] + $search['points'] : [])
              + ($seasonal !== null ? ['seasonal' => $seasonal] : [])
              + ($spike !== null ? ['spike_reference' => $spike] : [])
              + ($dilution !== null ? ['impression_dilution' => $dilution] : [])
              + ($shallow ?? []),
            // A diluted decline weighs what the human visitors lost, a pure echo weighs nothing,
            // and neither does a decline last year already showed, a spike leaving the window
            // or a CTR diluted by more impressions.
            'impact_score' => $engaged !== null
                ? ($severity === InsightSeverity::WARNING ? abs($engaged['delta_pct']) : 0.0)
                : ($nonHuman || $seasonal !== null || $spike !== null || $dilution !== null ? 0.0 : abs($deltaPct)),
            'detected_at' => $detectedAt,
        ]);
    }

    /**
     * Is this apparent improvement too large to be credible?
     *
     * Applies to GA4 users only. Analytics counts whoever loads the page; GSC counts
     * who chose the site in a search result. When the former multiplies while the
     * latter is flat or falling, the extra sessions did not come from search, and bot
     * traffic is the usual explanation. Reporting that as a cheerful INFO
     * ("Users +416%") is worse than saying nothing.
     *
     * GSC clicks are the corroborating signal rather than impressions: impressions
     * move with Google's serving decisions, clicks with actual human intent.
     *
     * Deliberately narrow — only GA4 users, only upward, only past a large threshold.
     * A genuine campaign or viral spike will also trip it, which is acceptable: the
     * insight says "check this", not "this is bots".
     */
    private function isImplausibleSurge(string $site, ?int $siteId, string $metric, float $deltaPct): bool
    {
        if ($metric !== 'users_28d') {
            return false;
        }

        $config = config('monitoring.what_changed.implausible_surge', []);
        $surgePct = (float) ($config['surge_pct'] ?? 100);

        if ($surgePct <= 0.0 || $deltaPct < $surgePct) {
            return false;
        }

        // Google + Bing clicks (see SEARCH CLICKS NOTE): a rise carried by Bing visitors
        // is corroborated too.
        $clicks = $this->searchClicks($site, $siteId);

        // No search coverage to compare against — cannot judge, so stay silent rather
        // than accuse.
        if ($clicks === null || $clicks['previous'] <= 0.0) {
            return false;
        }

        $clicksDeltaPct = ($clicks['current'] - $clicks['previous']) / abs($clicks['previous']) * 100;
        $corroborationPct = (float) ($config['corroboration_pct'] ?? 10);

        return $clicksDeltaPct < $corroborationPct;
    }

    /**
     * Google clicks and impressions of both weeks, when a CTR decline is only the effect
     * of more impressions (see CTR DILUTION NOTE); null when clicks were lost, when the
     * impressions did not rise, or when a value is missing.
     *
     * Google alone, not Google + Bing: ctr_28d is Google's.
     *
     * @return array{clicks_previous: float, clicks_current: float, impressions_previous: float, impressions_current: float}|null
     */
    private function impressionDilution(string $site, ?int $siteId): ?array
    {
        $previousClicks = KpiSnapshot::averageBetween($site, KpiSource::GSC, 'clicks_28d', 14, 7, $siteId);
        $currentClicks = KpiSnapshot::averageOver($site, KpiSource::GSC, 'clicks_28d', 7, $siteId);
        $previousImpressions = KpiSnapshot::averageBetween($site, KpiSource::GSC, 'impressions_28d', 14, 7, $siteId);
        $currentImpressions = KpiSnapshot::averageOver($site, KpiSource::GSC, 'impressions_28d', 7, $siteId);

        if ($previousClicks === null || $currentClicks === null || $previousImpressions === null || $currentImpressions === null) {
            return null;
        }

        $minClicksRatio = (float) config('monitoring.what_changed.ctr_dilution_min_clicks_ratio', 0.95);

        if ($currentImpressions <= $previousImpressions || $currentClicks < $previousClicks * $minClicksRatio) {
            return null;
        }

        return [
            'clicks_previous' => $previousClicks,
            'clicks_current' => $currentClicks,
            'impressions_previous' => $previousImpressions,
            'impressions_current' => $currentImpressions,
        ];
    }

    /**
     * The same week-over-week move one year back, when this clicks/users DECLINE repeats it.
     *
     * Windows shifted by monitoring.seasonality.offset_days: this week = [now - offset - 7,
     * now - offset], last week = [now - offset - 14, now - offset - 7]. Clicks use Google
     * alone (Bing is too young to have a year of history); users use GA4. Last year is
     * usable only when its reference week reaches the metric's own min_volume floor. The
     * decline is seasonal when last year fell too (delta < 0) and this year's fall does not
     * exceed it by more than monitoring.seasonality.tolerance_pts. Null otherwise, and
     * always null while no data that old exists.
     *
     * @param  array<string,float>  $minVolume
     * @return array{previous: float, current: float, delta_pct: float, offset_days: int}|null
     */
    private function seasonalDecline(string $site, ?int $siteId, string $metric, float $deltaPct, array $minVolume): ?array
    {
        if (! in_array($metric, ['clicks_28d', 'users_28d'], true)) {
            return null;
        }

        $offsetDays = (int) config('monitoring.seasonality.offset_days', 364);
        $tolerancePts = (float) config('monitoring.seasonality.tolerance_pts', 15);
        $source = $metric === 'clicks_28d' ? KpiSource::GSC : KpiSource::GA4;

        $current = KpiSnapshot::averageBetween($site, $source, $metric, $offsetDays + 7, $offsetDays, $siteId);
        $previous = KpiSnapshot::averageBetween($site, $source, $metric, $offsetDays + 14, $offsetDays + 7, $siteId);

        if ($current === null || $previous === null || $previous <= 0.0 || $previous < (float) ($minVolume[$metric] ?? 0.0)) {
            return null;
        }

        $lastYearDeltaPct = ($current - $previous) / $previous * 100;

        if ($lastYearDeltaPct >= 0 || abs($deltaPct) > abs($lastYearDeltaPct) + $tolerancePts) {
            return null;
        }

        return [
            'previous' => $previous,
            'current' => $current,
            'delta_pct' => round($lastYearDeltaPct, 2),
            'offset_days' => $offsetDays,
        ];
    }

    /**
     * Site position over a window, weighted by the impressions behind each snapshot.
     *
     * Window: [now - $fromDaysAgo, now - $toDaysAgo], open-ended when $toDaysAgo is null
     * (same bounds as KpiSnapshot::averageBetween() / averageOver()). The weight of a
     * snapshot is its meta.impressions_considered, else the GSC impressions_28d captured
     * at the same instant for the same site, else 1. Without any weight information the
     * result is the plain mean, as before. A snapshot without weight among weighted ones
     * counts for 1 impression: it is outvoted rather than trusted.
     *
     * `considered` is the mean of the known meta.impressions_considered (null when no
     * snapshot of the window carries it: old snapshots). `source` is the most frequent
     * meta.position_source (null when none carries it).
     *
     * @return array{position: float, considered: float|null, source: string|null}|null
     */
    private function positionWindow(string $site, ?int $siteId, int $fromDaysAgo, ?int $toDaysAgo): ?array
    {
        $window = function ($query) use ($fromDaysAgo, $toDaysAgo) {
            return $toDaysAgo === null
                ? $query->where('captured_at', '>=', now()->subDays($fromDaysAgo))
                : $query->whereBetween('captured_at', [now()->subDays($fromDaysAgo), now()->subDays($toDaysAgo)]);
        };

        $positions = $window(KpiSnapshot::forSite($site, $siteId)
            ->where('source', KpiSource::GSC->value)
            ->where('metric', 'position_28d'))
            ->get();

        // A window straddling the switch to the GSC site position keeps only the snapshots
        // of the current method: averaging the two would measure neither.
        $current = $positions->filter(fn (KpiSnapshot $snapshot): bool => ($snapshot->meta['position_source'] ?? null) === 'gsc_aggregate');

        if ($current->isNotEmpty() && $current->count() < $positions->count()) {
            $positions = $current;
        }

        if ($positions->isEmpty()) {
            return null;
        }

        $impressions = $window(KpiSnapshot::forSite($site, $siteId)
            ->where('source', KpiSource::GSC->value)
            ->where('metric', 'impressions_28d'))
            ->get()
            ->mapWithKeys(fn (KpiSnapshot $snapshot): array => [$snapshot->captured_at->toDateTimeString() => (float) $snapshot->value]);

        $weightedSum = 0.0;
        $weightTotal = 0.0;
        $known = [];
        $sources = [];

        foreach ($positions as $snapshot) {
            $meta = $snapshot->meta ?? [];
            $considered = isset($meta['impressions_considered']) && is_numeric($meta['impressions_considered'])
                ? (float) $meta['impressions_considered']
                : null;

            if ($considered !== null) {
                $known[] = $considered;
            }

            if (isset($meta['position_source']) && is_string($meta['position_source'])) {
                $sources[] = $meta['position_source'];
            }

            $weight = max(0.0, $considered ?? $impressions->get($snapshot->captured_at->toDateTimeString()) ?? 1.0);

            $weightedSum += (float) $snapshot->value * $weight;
            $weightTotal += $weight;
        }

        $counts = array_count_values($sources);
        arsort($counts);

        return [
            'position' => $weightTotal > 0.0
                ? $weightedSum / $weightTotal
                : (float) $positions->avg('value'),
            'considered' => $known === [] ? null : array_sum($known) / count($known),
            'source' => $counts === [] ? null : (string) array_key_first($counts),
        ];
    }

    /**
     * Are the two position windows fit to be compared?
     *
     * Not when either rests on fewer than what_changed.position_min_considered_impressions
     * impressions (mean of the known impressions_considered), nor when they were computed
     * by different methods (position_source: the legacy filtered query pool on one side,
     * the GSC site aggregate on the other). Unknown values (snapshots captured
     * before the field existed) never block: only the older floors apply to them.
     *
     * @param  array{position: float, considered: float|null, source: string|null}|null  $now
     * @param  array{position: float, considered: float|null, source: string|null}|null  $before
     */
    private function positionWindowsComparable(?array $now, ?array $before): bool
    {
        if ($now === null || $before === null) {
            return true;
        }

        $minConsidered = (float) config('monitoring.what_changed.position_min_considered_impressions', 100);

        foreach ([$now, $before] as $window) {
            if ($minConsidered > 0.0 && $window['considered'] !== null && $window['considered'] < $minConsidered) {
                return false;
            }
        }

        // A window of the GSC site position (gsc_aggregate) is never compared with one that
        // lacks it, snapshots without a source included: those are older than the field
        // and come from the filtered query pool, a different quantity.
        if (($now['source'] === 'gsc_aggregate') !== ($before['source'] === 'gsc_aggregate')) {
            return false;
        }

        return $now['source'] === null || $before['source'] === null || $now['source'] === $before['source'];
    }

    /**
     * Google + Bing clicks of this week (last 7 days) against last week (days -14 → -7),
     * by the shared rule of SearchEngineClicks::compare(): an engine counts only with a
     * value in both weeks. Null when no engine has both. `points` holds every engine's
     * own averages, counted or not.
     *
     * @return array{previous: float, current: float, engines: list<string>, points: array<string, array{previous: ?float, current: ?float}>}|null
     */
    private function searchClicks(string $site, ?int $siteId): ?array
    {
        $points = [];

        foreach (SearchEngineClicks::SERIES as $engine => [$source, $metric]) {
            $points[$engine] = [
                'previous' => KpiSnapshot::averageBetween($site, $source, $metric, 14, 7, $siteId),
                'current' => KpiSnapshot::averageOver($site, $source, $metric, 7, $siteId),
            ];
        }

        $comparison = SearchEngineClicks::compare($points);

        return $comparison === null ? null : $comparison + ['points' => $points];
    }

    /**
     * Does a clicks or position decline still hold against the site's typical day?
     *
     * Null when it does (or when it cannot be judged: no Site, no GSC daily series, too
     * little history), and the decline keeps its severity. Otherwise the typical-day
     * reference, and the decline is not a regression (see SPIKE REFERENCE NOTE).
     *
     * Clicks: the Google part of the reference becomes median daily clicks x 28 (Bing
     * keeps its own reference), then the decline must still reach min_decline_pct and
     * the clicks volume floor. Position: the reference becomes the median daily
     * position, and the decline must still reach the significance threshold.
     *
     * @param  array{previous: float, current: float, engines: list<string>, points: array<string, array{previous: ?float, current: ?float}>}|null  $search
     * @param  array<string, float>  $minVolume
     * @return array{median_daily: float, robust_previous: float, robust_delta_pct: ?float, baseline_days: int}|null
     */
    private function spikeReference(
        ?Site $siteModel,
        string $metric,
        float $current,
        ?array $search,
        float $significancePct,
        array $minVolume,
    ): ?array {
        if ($siteModel === null) {
            return null;
        }

        if ($metric === 'clicks_28d' && ($search === null || ! in_array('google', $search['engines'], true))) {
            return null;
        }

        $config = config('monitoring.what_changed.spike_reference', []);
        $days = $this->kpiCollector->collectGscDaily(
            $siteModel,
            now()->subDays((int) ($config['lookback_days'] ?? 90)),
            now()->subDay(),
        );

        if ($days === null) {
            return null;
        }

        // The reference week's snapshots end 8 days ago: later days belong to the current
        // period. GSC omits days without data; from the first day it has, a missing day
        // is a day with no clicks and no position.
        $first = new \DateTimeImmutable((string) array_key_first($days));
        $cutoff = new \DateTimeImmutable(now()->subDays(8)->format('Y-m-d'));
        $baseline = [];

        for ($day = $first; $day <= $cutoff; $day = $day->modify('+1 day')) {
            $baseline[] = $days[$day->format('Y-m-d')] ?? ['clicks' => 0.0, 'impressions' => 0.0, 'position' => null];
        }

        $values = $metric === 'position_28d'
            ? array_values(array_filter(array_column($baseline, 'position'), fn ($p) => $p !== null))
            : array_column($baseline, 'clicks');

        if (count($values) < (int) ($config['min_baseline_days'] ?? 14)) {
            return null;
        }

        $median = $this->median($values);

        if ($metric === 'position_28d') {
            $robustDelta = $median > 0.0 ? ($current - $median) / $median * 100 : null;

            if ($robustDelta !== null && $robustDelta >= $significancePct) {
                return null;
            }

            $robustPrevious = $median;
        } else {
            $robustPrevious = $median * 28 + ($search['previous'] - (float) $search['points']['google']['previous']);
            $robustDelta = $robustPrevious > 0.0 ? ($current - $robustPrevious) / $robustPrevious * 100 : null;
            $minDeclinePct = max($significancePct, (float) config('monitoring.what_changed.traffic_change.min_decline_pct', 30));

            if ($robustDelta !== null && $robustDelta <= -$minDeclinePct
                && max($current, $robustPrevious) >= (float) ($minVolume['clicks_28d'] ?? 10.0)) {
                return null;
            }
        }

        return [
            'median_daily' => round($median, 2),
            'robust_previous' => round($robustPrevious, 2),
            'robust_delta_pct' => $robustDelta !== null ? round($robustDelta, 2) : null,
            'baseline_days' => count($values),
        ];
    }

    /**
     * @param  list<float>  $values  Not empty.
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }

    /**
     * Title label of a change: the metric's own, except for clicks that include Bing,
     * which name the engines counted ("Search clicks (Google + Bing)").
     *
     * @param  array{source: KpiSource, metric: string, label: string, type: InsightType, lower_is_better: bool}  $def
     * @param  array{engines: list<string>}|null  $search
     */
    private function changeLabel(array $def, ?array $search): string
    {
        if ($search === null || ! in_array('bing', $search['engines'], true)) {
            return $def['label'];
        }

        return sprintf('Search clicks (%s)', implode(' + ', SearchEngineClicks::names($search['engines'])));
    }

    /**
     * The site's latest GA4 engagement rate (%, 0-100) when it is bot-like, else null.
     *
     * Applies to GA4 users only. Null too when no engagement snapshot exists
     * (nothing to judge by, behaviour unchanged) or when the guard is disabled.
     * Decided on the value rounded to one decimal, strictly below the threshold,
     * exactly as the UI does (isLowEngagement): 9.94 is shown "9.9%" and is low,
     * 9.95 is shown "10%" and is not.
     */
    private function lowEngagementRate(string $site, ?int $siteId, string $metric): ?float
    {
        if ($metric !== 'users_28d') {
            return null;
        }

        $rate = KpiSnapshot::latestFor($site, KpiSource::GA4, 'engagement_rate_28d', $siteId)?->value;

        return $this->botLikeEngagementRate($rate === null ? null : (float) $rate);
    }

    /**
     * Engagement rate (%) that makes a users DECLINE an echo of non-human traffic, else null.
     *
     * users_28d is itself a rolling 28-day value: when a robot spike leaves the window
     * the metric falls although no real visitor was lost. As the robots leave, the
     * rate climbs back (a latest rate of 16 % or an averaged week above the threshold
     * does not clear the series), so the decline is judged on the LOWEST rate of the
     * compared fortnight (reference + current windows): a bot-like reading at any
     * moment of it marks the users series as contaminated. Same shared rule
     * (botLikeEngagementRate) and same guard switch as lowEngagementRate(); the
     * returned value is that minimum.
     */
    private function windowEchoEngagementRate(string $site, ?int $siteId, string $metric): ?float
    {
        if ($metric !== 'users_28d') {
            return null;
        }

        $lowest = KpiSnapshot::minimumOver($site, KpiSource::GA4, 'engagement_rate_28d', 14, $siteId);

        return $this->botLikeEngagementRate($lowest);
    }

    /**
     * Engaged sessions of both windows when a users DECLINE is diluted by robots, else null.
     *
     * Engaged sessions = sessions_28d × engagement_rate_28d / 100, each averaged like
     * users_28d (last 7 days against days -14 → -7). The decline is diluted when the
     * users fell at least monitoring.what_changed.traffic_change.non_human_gap_pts points
     * more than the engaged sessions did. Null when any of the four snapshots is missing,
     * when the reference has no engaged session, or when the gap is smaller.
     *
     * @return array{previous: float, current: float, delta_pct: float}|null
     */
    private function dilutedDecline(string $site, ?int $siteId, string $metric, float $usersDeltaPct): ?array
    {
        if ($metric !== 'users_28d') {
            return null;
        }

        $gapPts = (float) config('monitoring.what_changed.traffic_change.non_human_gap_pts', 20);

        $sessionsCurrent = KpiSnapshot::averageOver($site, KpiSource::GA4, 'sessions_28d', 7, $siteId);
        $rateCurrent = KpiSnapshot::averageOver($site, KpiSource::GA4, 'engagement_rate_28d', 7, $siteId);
        $sessionsPrevious = KpiSnapshot::averageBetween($site, KpiSource::GA4, 'sessions_28d', 14, 7, $siteId);
        $ratePrevious = KpiSnapshot::averageBetween($site, KpiSource::GA4, 'engagement_rate_28d', 14, 7, $siteId);

        if ($sessionsCurrent === null || $rateCurrent === null || $sessionsPrevious === null || $ratePrevious === null) {
            return null;
        }

        $previous = $sessionsPrevious * $ratePrevious / 100;
        $current = $sessionsCurrent * $rateCurrent / 100;

        if ($previous <= 0.0) {
            return null;
        }

        $engagedDeltaPct = ($current - $previous) / $previous * 100;

        if ($usersDeltaPct - $engagedDeltaPct > -$gapPts) {
            return null;
        }

        return ['previous' => $previous, 'current' => $current, 'delta_pct' => $engagedDeltaPct];
    }

    /**
     * Pages per session of the sessions a users decline lost, and of those it kept, when
     * the lost ones viewed at most traffic_change.non_human_pages_ratio times as many
     * pages as the kept ones (see SHALLOW SESSIONS NOTE). Null otherwise, for another
     * metric, or without sessions and pageviews snapshots for both weeks.
     *
     * @return array{lost_pages_per_session: float, pages_per_session: float}|null
     */
    private function shallowLostSessions(string $site, ?int $siteId, string $metric): ?array
    {
        if ($metric !== 'users_28d') {
            return null;
        }

        $sessionsCurrent = KpiSnapshot::averageOver($site, KpiSource::GA4, 'sessions_28d', 7, $siteId);
        $sessionsPrevious = KpiSnapshot::averageBetween($site, KpiSource::GA4, 'sessions_28d', 14, 7, $siteId);
        $pageviewsCurrent = KpiSnapshot::averageOver($site, KpiSource::GA4, 'pageviews_28d', 7, $siteId);
        $pageviewsPrevious = KpiSnapshot::averageBetween($site, KpiSource::GA4, 'pageviews_28d', 14, 7, $siteId);

        if ($sessionsCurrent === null || $sessionsPrevious === null || $pageviewsCurrent === null || $pageviewsPrevious === null
            || $sessionsCurrent <= 0.0 || $sessionsPrevious <= $sessionsCurrent) {
            return null;
        }

        $kept = $pageviewsCurrent / $sessionsCurrent;
        $lost = max(0.0, $pageviewsPrevious - $pageviewsCurrent) / ($sessionsPrevious - $sessionsCurrent);
        $ratio = (float) config('monitoring.what_changed.traffic_change.non_human_pages_ratio', 0.5);

        if ($ratio <= 0.0 || $lost > $kept * $ratio) {
            return null;
        }

        return ['lost_pages_per_session' => round($lost, 2), 'pages_per_session' => round($kept, 2)];
    }

    /**
     * The given GA4 engagement rate (%, 0-100) when it is bot-like, else null.
     *
     * The shared rule (see lowEngagementRate()): null when the rate is unknown or
     * the guard is disabled; otherwise decided on the value rounded to one decimal,
     * strictly below monitoring.what_changed.low_engagement_rate.
     */
    public function botLikeEngagementRate(?float $rate): ?float
    {
        $threshold = (float) config('monitoring.what_changed.low_engagement_rate', 10);

        if ($threshold <= 0.0 || $rate === null) {
            return null;
        }

        return round($rate, 1) < $threshold ? $rate : null;
    }

    /**
     * Build a concise, human-readable title for a KPI change insight.
     *
     * Examples:
     *   "Clicks -23% on example.com (1,240 → 955)"
     *   "Avg position improved 8.2 → 5.1 on example.com"
     *   "CTR +12% on example.com (2.1% → 2.4%)"
     */
    private function buildTitle(
        string $label,
        string $site,
        float $previous,
        float $current,
        float $deltaPct,
        string $direction,
        string $metric,
    ): string {
        $sign = $deltaPct >= 0 ? '+' : '';
        $isPercentMetric = $metric === 'ctr_28d';
        $isPosition = $metric === 'position_28d';

        if ($isPosition) {
            // Position phrasing uses direction word rather than raw ± sign because
            // the numerical direction is confusing without context (lower = better).
            $verb = $direction === 'improvement' ? 'improved' : 'declined';

            return sprintf(
                '%s %s %.1f → %.1f on %s',
                $label,
                $verb,
                $previous,
                $current,
                $site,
            );
        }

        if ($isPercentMetric) {
            // CTRs are often below 1 %, where one decimal renders a large relative
            // change as "0.1% → 0.1%": start at two there, and add decimals until
            // two different rates read differently.
            $decimals = max($previous, $current) < 1.0 ? 2 : 1;

            while ($decimals < 4 && $previous !== $current
                && number_format($previous, $decimals) === number_format($current, $decimals)) {
                $decimals++;
            }

            return sprintf(
                '%s %s%.1f%% on %s (%.*f%% → %.*f%%)',
                $label,
                $sign,
                $deltaPct,
                $site,
                $decimals,
                $previous,
                $decimals,
                $current,
            );
        }

        // Integer-style metrics (clicks, impressions, users).
        return sprintf(
            '%s %s%.0f%% on %s (%s → %s)',
            $label,
            $sign,
            $deltaPct,
            $site,
            number_format((int) round($previous)),
            number_format((int) round($current)),
        );
    }

    /**
     * Detect a probable Google core update signature.
     *
     * Heuristic: if a large fraction of the portfolio's sites all experience a
     * significant position change in the same week, it is very unlikely to be
     * site-specific work — it looks like an algorithmic ranking event. We flag it
     * as an INFO insight so the operator knows to check search news before
     * over-reacting to individual site regressions.
     *
     * @param  list<string>  $sites
     * @param  array<string, array{detected_at: \DateTimeInterface|null, snoozed_until: \DateTimeInterface|null, notified_at: \DateTimeInterface|null, duplicate_of: string|null}>  $lifecycles  See lifecyclesOf().
     */
    private function detectCoreUpdate(
        Team $team,
        array $sites,
        int $sitesWithPositionMovement,
        array $config,
        \DateTimeInterface $detectedAt,
        array $lifecycles,
    ): bool {
        $minSites = (int) ($config['core_update_min_sites'] ?? 4);
        $minFraction = (float) ($config['core_update_site_fraction'] ?? 0.5);
        $totalSites = count($sites);

        if ($totalSites < $minSites) {
            return false;
        }

        $fraction = $sitesWithPositionMovement / $totalSites;

        if ($fraction < $minFraction) {
            return false;
        }

        $this->createInsight($lifecycles, [
            'team_id' => $team->id,
            'site' => 'portfolio',
            'monitor_id' => null,
            'type' => InsightType::POSITION_CHANGE,
            'severity' => InsightSeverity::INFO,
            'title' => 'Portfolio-wide ranking movement detected — probable Google core update',
            'payload' => [
                'sites_total' => $totalSites,
                'sites_with_position_change' => $sitesWithPositionMovement,
                'fraction' => round($fraction, 2),
            ],
            'impact_score' => round($fraction * 100, 2),
            'detected_at' => $detectedAt,
        ]);

        return true;
    }

    /**
     * Detect sites where the GA4 tag appears broken.
     *
     * A site is flagged when:
     *   - GA4 users_28d average over the last 7 days == 0 (or null / absent)
     *   - Google + Bing clicks (clicks_28d + bing_clicks_28d) averaged over the last
     *     7 days > 0
     *
     * Real traffic is reaching the site (search confirms clicks) but GA4 is
     * reporting nothing — the most likely explanation is a broken or missing tag.
     * This is surfaced as a WARNING because it silently invalidates all GA4-based
     * decisions while producing no obvious error in the app.
     *
     * @param  list<string>  $sites
     * @param  array<string, int>  $siteMonitorMap
     * @param  array<string, int|null>  $siteSiteIdMap
     * @param  array<string, array{detected_at: \DateTimeInterface|null, snoozed_until: \DateTimeInterface|null, notified_at: \DateTimeInterface|null, duplicate_of: string|null}>  $lifecycles  See lifecyclesOf().
     * @return list<string>
     */
    private function detectBrokenGa4(
        Team $team,
        array $sites,
        array $siteMonitorMap,
        array $siteSiteIdMap,
        \DateTimeInterface $detectedAt,
        array $lifecycles,
    ): array {
        $brokenSites = [];

        foreach ($sites as $site) {
            $ga4Users = KpiSnapshot::averageOver($site, KpiSource::GA4, 'users_28d', 7, $siteSiteIdMap[$site] ?? null);

            // Google + Bing clicks of the last 7 days. Nothing is compared here, so an
            // engine counts as soon as it has a value.
            $clicks = [];

            foreach (SearchEngineClicks::SERIES as $engine => [$source, $metric]) {
                $clicks[$engine] = KpiSnapshot::averageOver($site, $source, $metric, 7, $siteSiteIdMap[$site] ?? null);
            }

            $searchClicks = (float) array_sum(array_filter($clicks, static fn (?float $value): bool => $value !== null));

            // GA4 absent or zero while search shows real traffic → probable broken tag.
            if (($ga4Users === null || $ga4Users == 0.0) && $searchClicks > 0.0) {
                $brokenSites[] = $site;

                // The engines that actually show traffic. Google alone keeps the title
                // of the insights already open; otherwise the title names the engines.
                $engines = array_keys(array_filter($clicks, static fn (?float $value): bool => $value !== null && $value > 0.0));
                $shownBy = $engines === ['google']
                    ? 'Search Console'
                    : sprintf('search (%s)', implode(', ', SearchEngineClicks::names($engines)));

                $this->createInsight($lifecycles, [
                    'team_id' => $team->id,
                    'site' => $site,
                    'site_id' => $siteSiteIdMap[$site] ?? null,
                    'monitor_id' => $siteMonitorMap[$site],
                    'type' => InsightType::TRAFFIC_CHANGE,
                    'severity' => InsightSeverity::WARNING,
                    'title' => sprintf(
                        'GA4 reporting zero users while %s shows traffic on %s — tracking tag likely broken',
                        $shownBy,
                        $site,
                    ),
                    'payload' => [
                        // gsc_clicks + ga4_users is the shape InsightReportText recognises.
                        'gsc_clicks' => $clicks['google'] ?? 0.0,
                        'bing_clicks' => $clicks['bing'],
                        'search_clicks' => $searchClicks,
                        'engines' => $engines,
                        'ga4_users' => $ga4Users ?? 0,
                    ],
                    'impact_score' => $searchClicks,  // magnitude proxy: how much traffic is untracked
                    'detected_at' => $detectedAt,
                ]);
            }
        }

        return $brokenSites;
    }

    /**
     * Determine whether a metric delta meets the absolute volume floor.
     *
     * Volume floor rationale
     * ──────────────────────
     * Pure-percentage thresholds fire on near-zero-traffic sites: 3→2 clicks is
     * −33%, a "WARNING" that no operator can act on. This guard suppresses such
     * noise before an Insight is persisted.
     *
     * How the floor is measured
     * ─────────────────────────
     * - clicks_28d / impressions_28d / users_28d  : max(current, previous) ≥ floor.
     *   "max" is used so that a recovery (e.g. 2→15) is not filtered out: the
     *   post-recovery value shows real traffic has returned.
     *
     * - position_28d / ctr_28d : these metrics have no intrinsic "volume". A site
     *   ranked at position 50 with 1 impression is meaningless; a site ranked at
     *   position 50 with 10 000 impressions is highly actionable. We therefore proxy
     *   volume via the site's recent 7-day GSC impressions average. If impressions
     *   are below the floor (or absent), the position/ctr signal is suppressed.
     *
     * - ctr_28d, second gate : impressions alone are not enough. A rate needs a
     *   numerator. Production fired "CTR -90.9% (0.5% -> 0.0%)" on a site with 0 clicks
     *   for the whole month (one single lost click) and "CTR -43.2% (0.0% -> 0.0%)" —
     *   a change between two values that both render as zero. CTR deltas therefore also
     *   require a real click baseline (monitoring.what_changed.min_ctr_clicks).
     *
     * @param  array<string,float>  $minVolume  Keyed by metric name, sourced from config.
     */
    private function meetsVolumeFloor(
        string $site,
        ?int $siteId,
        string $metric,
        float $current,
        float $previous,
        array $minVolume,
    ): bool {
        $floor = (float) ($minVolume[$metric] ?? 0.0);

        // No floor configured → always passes.
        if ($floor <= 0.0) {
            return true;
        }

        if ($metric === 'position_28d' || $metric === 'ctr_28d') {
            // Proxy: use the site's most recent 7-day GSC impressions average.
            // If impressions data is absent the site has no GSC coverage — skip.
            $impressions = KpiSnapshot::averageOver($site, KpiSource::GSC, 'impressions_28d', 7, $siteId);

            if ($impressions === null || $impressions < $floor) {
                return false;
            }

            // CTR needs a second, stricter gate: a rate is meaningless without a click
            // baseline. On a site sitting at 0 clicks, a single click appearing or
            // vanishing swings CTR by 100% while carrying no signal at all.
            if ($metric === 'ctr_28d') {
                $minClicks = (float) config('monitoring.what_changed.min_ctr_clicks', 10);

                if ($minClicks > 0.0) {
                    $clicks = KpiSnapshot::averageOver($site, KpiSource::GSC, 'clicks_28d', 7, $siteId);

                    return $clicks !== null && $clicks >= $minClicks;
                }
            }

            return true;
        }

        // Direct metrics: max(current, previous) must reach the floor.
        return max($current, $previous) >= $floor;
    }

    /**
     * The Site behind a monitored hostname, to read its per-site SEO alert floors.
     * Null when no Site matches (global defaults apply).
     */
    private function resolveSite(string $hostname, ?int $siteId, int $teamId): ?Site
    {
        return ($siteId !== null ? Site::withoutGlobalScopes()->find($siteId) : null)
            ?? Site::findByHostname($hostname, $teamId);
    }

    /**
     * Does the reference (previous-week) period carry enough volume for a variation
     * to be worth an alert? Complements meetsVolumeFloor(), which only looks at
     * max(current, previous) and at the *current* impressions for position/ctr — a
     * site ramping 1 -> 10 impressions/day passes both while its position and users
     * are statistically meaningless.
     *
     * Floors come from the Site overrides, else monitoring.seo_alert_min_*.
     *
     * - users_28d: the reference users value must reach seo_alert_min_users.
     * - impressions_28d: the reference value must reach seo_alert_min_impressions.
     * - every other GSC metric: the reference GSC impressions_28d must. When it is
     *   unknown (also for the current week), position/ctr are suppressed (no volume
     *   evidence at all) while clicks stay governed by their own floor.
     */
    private function meetsReferenceVolume(string $site, ?int $siteId, string $metric, float $previous, ?Site $siteModel): bool
    {
        $minImpressions = $siteModel?->seoAlertMinImpressions() ?? (float) config('monitoring.seo_alert_min_impressions', 100);
        $minUsers = $siteModel?->seoAlertMinUsers() ?? (float) config('monitoring.seo_alert_min_users', 200);

        if ($metric === 'users_28d') {
            return $minUsers <= 0.0 || $previous >= $minUsers;
        }

        if ($minImpressions <= 0.0) {
            return true;
        }

        if ($metric === 'impressions_28d') {
            return $previous >= $minImpressions;
        }

        // No reference-week impressions captured: fall back to the current week, the
        // same proxy meetsVolumeFloor() uses.
        $reference = KpiSnapshot::averageBetween($site, KpiSource::GSC, 'impressions_28d', 14, 7, $siteId)
            ?? KpiSnapshot::averageOver($site, KpiSource::GSC, 'impressions_28d', 7, $siteId);

        if ($reference === null) {
            return ! in_array($metric, ['position_28d', 'ctr_28d'], true);
        }

        return $reference >= $minImpressions;
    }
}
