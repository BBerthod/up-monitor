<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Team;
use Illuminate\Support\Facades\Log;

/**
 * Compares the latest KPI snapshot against historical baselines and creates
 * BusinessKpiIncident records when thresholds are breached.
 *
 * Thresholds (configurable via config/monitoring.php or .env):
 *   Minor regression:  delta ≤ -10 % over 7 days
 *   Major regression:  delta ≤ -25 % over 7 days  OR  delta ≤ -40 % over 30 days
 *
 * TTFB (ttfb_p50_ms) must also rise by an absolute number of ms over the same
 * baseline (monitoring.kpi.ttfb_min_increase_ms), and hold over consecutive
 * collections (monitoring.kpi.ttfb_confirmations) before an incident opens:
 * the nightly TTFB is noisy, a single slow 03:00 probe is not an incident.
 *
 * Deduplication:
 *   One open incident per (site, source, metric) and owner: the site the snapshot was
 *   collected for, else the team of a monitor without a site (see
 *   BusinessKpiIncident::scopeForOwner). A new incident is created only when
 *   there is no open one. An incident is auto-resolved when the metric recovers above
 *   its threshold.
 *
 * Metrics for which a *higher* value is worse (e.g. TTFB, position) are treated as
 * regressions when the value *increases* — configure them via kpiMetricsHigherIsWorse().
 */
class KpiRegressionDetector
{
    /**
     * Metrics where an *increase* is a regression (e.g. response time, average position).
     * All other metrics treat a *decrease* as a regression.
     */
    private const HIGHER_IS_WORSE = [
        'ttfb_p50_ms',
        'position_28d',
        'position_clean_28d',
    ];

    /**
     * Metrics recorded for display only. A rate is not a volume: a few points
     * of engagement would read as a "-10 %" traffic regression. ttfb_p95_ms is
     * the slowest of five probes (KpiCollector::TTFB_SAMPLE_COUNT), one slow
     * answer is enough to move it: TTFB alerts rely on the median, ttfb_p50_ms.
     */
    private const NOT_ANALYSED = [
        'engagement_rate_28d',
        'ttfb_p95_ms',
        'position_clean_28d',
    ];

    /**
     * TTFB alerts held back from webhook channels until the end of the
     * collection wave, keyed by owning team (see flushTtfbWebhookDigest()).
     *
     * @var array<int, list<array{incident: BusinessKpiIncident, threshold: float|null}>>
     */
    private array $pendingTtfbWebhookAlerts = [];

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly TrendAlertDeduplicator $deduplicator,
    ) {}

    /**
     * Send the TTFB alerts held back during the wave: one webhook per channel
     * and per team, listing every alert. The 03:00 collection raises dozens of
     * TTFB alerts at once, and each webhook wakes an agent on the other side:
     * one run per alert ran several runs in parallel on the same problem.
     * Does nothing when the wave raised no TTFB alert.
     */
    public function flushTtfbWebhookDigest(): void
    {
        $pending = $this->pendingTtfbWebhookAlerts;
        $this->pendingTtfbWebhookAlerts = [];

        foreach ($pending as $teamId => $alerts) {
            $channels = NotificationChannel::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('is_active', true)
                ->where('type', ChannelType::WEBHOOK->value)
                ->get();

            if ($channels->isEmpty()) {
                continue;
            }

            $payload = $this->ttfbDigestPayload($alerts);

            foreach ($channels as $channel) {
                $this->notificationService->notifyBusinessKpiDigest($channel, $payload);
            }

            foreach ($alerts as $alert) {
                if ($alert['incident']->notification_sent_at === null) {
                    $alert['incident']->markNotified();
                }
            }
        }
    }

    /**
     * Analyse all snapshots for the given site and fire incidents / resolve existing ones.
     *
     * @param  list<KpiSnapshot>  $snapshots  Fresh snapshots just collected for the site.
     * @param  int|null  $teamId  Owning team, when the caller already knows it.
     *                            Monitors with no Site row are a supported state
     *                            (see OrphanMonitorDetector), and their site key
     *                            matches no Site — without this the notification
     *                            could not be attributed and would be dropped.
     */
    public function analyse(string $site, array $snapshots, ?int $teamId = null): void
    {
        foreach ($snapshots as $snapshot) {
            if (in_array($snapshot->metric, self::NOT_ANALYSED, true)) {
                $this->resolveIncidentsOfUnanalysedMetric($site, $snapshot, $teamId);

                continue;
            }

            $this->analyseOne($site, $snapshot, $teamId);
        }
    }

    // ──────────────────────────────────────────────────────────
    // Core analysis
    // ──────────────────────────────────────────────────────────

    private function analyseOne(string $site, KpiSnapshot $snapshot, ?int $teamId = null): void
    {
        $source = $snapshot->source;
        $metric = $snapshot->metric;
        $current = (float) $snapshot->value;
        // History is read for the site the snapshot was collected for, not for
        // every row sharing its hostname. A row written without a site (null)
        // is compared with the other rows written without a site only.
        $siteId = $snapshot->site_id;

        $this->resolveUnownedIncidents($site, $siteId, $teamId, $source, $metric);

        // The snapshot and, when the source needs confirmation, the ones
        // collected just before it. The baselines leave them all out, so they
        // describe the period before the suspected regression.
        $streak = $this->streak($site, $siteId, $snapshot);

        // Compute 7-day and 30-day baselines (averages excluding the streak).
        $baseline7d = $this->baseline($site, $siteId, $source, $metric, days: 7, excludeIds: array_keys($streak));
        $baseline30d = $this->baseline($site, $siteId, $source, $metric, days: 30, excludeIds: array_keys($streak));

        if ($baseline7d === null && $baseline30d === null) {
            // No history yet — nothing to compare.
            return;
        }

        $higherIsWorse = in_array($metric, self::HIGHER_IS_WORSE, true);
        $thresholds = $this->thresholds($teamId);

        // The latest value alone decides whether an open incident recovers;
        // a new incident needs the whole streak to agree.
        $severity = $this->computeSeverity($metric, $current, $baseline7d, $baseline30d, $higherIsWorse, $thresholds);
        $confirmed = $this->confirmedSeverity($streak, $source, $metric, $baseline7d, $baseline30d, $higherIsWorse, $thresholds);

        // Open incidents are read for the owner the analysis runs for: the site
        // the snapshot was collected for, else the team of the monitor without a
        // site. Another team's incident on the same hostname is neither found
        // here (so it does not stop this owner opening its own) nor resolved.
        $existingIncident = BusinessKpiIncident::findOpen($site, $source, $metric, $siteId, $teamId);

        if ($severity !== null) {
            // Regression detected.
            if ($existingIncident === null) {
                if ($confirmed === null) {
                    // Not held long enough yet: the next collection decides.
                    return;
                }

                if ($this->isPositionDilution($site, $siteId, $source, $metric, $baseline7d, $baseline30d)) {
                    return;
                }

                if ($this->isNonHumanDecline($site, $siteId, $source, $metric, $current, $baseline7d)) {
                    return;
                }

                if ($this->belowAlertVolume($site, $siteId, $source, $metric, $teamId)) {
                    return;
                }

                $deltaPct = $this->deltaPct($current, $baseline7d ?? $baseline30d);
                $incident = BusinessKpiIncident::create([
                    'site' => $site,
                    'site_id' => $siteId,
                    'team_id' => $teamId,
                    'source' => $source->value,
                    'metric' => $metric,
                    'severity' => $confirmed->value,
                    'baseline_value' => $baseline7d ?? $baseline30d,
                    'current_value' => $current,
                    'delta_pct' => $deltaPct,
                    'detected_at' => now(),
                ]);

                $threshold = $metric === 'ttfb_p50_ms'
                    ? $this->ttfbThreshold($confirmed, $baseline7d, $baseline30d, $thresholds)
                    : null;

                $this->sendIncidentNotification($incident, $teamId, $threshold);

                Log::warning('KPI regression detected', [
                    'site' => $site,
                    'source' => $source->value,
                    'metric' => $metric,
                    'severity' => $confirmed->value,
                    'delta_pct' => $deltaPct,
                    'current' => $current,
                    'baseline_7d' => $baseline7d,
                    'baseline_30d' => $baseline30d,
                ]);
            }
            // Else: incident already open — do not create duplicate.

        } elseif ($existingIncident !== null) {
            // Metric has recovered — auto-resolve the open incident.
            $existingIncident->resolve();

            Log::info('KPI regression resolved', [
                'incident_id' => $existingIncident->id,
                'site' => $site,
                'metric' => $metric,
                'current' => $current,
            ]);
        }
    }

    /**
     * Close what an earlier analysis opened on a metric that is no longer
     * analysed (ttfb_p95_ms before it left the alerts): nothing would ever
     * resolve it otherwise.
     */
    private function resolveIncidentsOfUnanalysedMetric(string $site, KpiSnapshot $snapshot, ?int $teamId): void
    {
        $this->resolveUnownedIncidents($site, $snapshot->site_id, $teamId, $snapshot->source, $snapshot->metric);

        BusinessKpiIncident::findOpen($site, $snapshot->source, $snapshot->metric, $snapshot->site_id, $teamId)?->resolve();
    }

    /**
     * Resolve the open incidents of this key that belong to nobody.
     *
     * Before site_id/team_id, incidents were keyed by hostname only. The backfill
     * leaves NULL on both columns the ones it cannot attribute (hostname declared
     * by several sites, or by none and monitored by no single team). No owner's
     * lookup finds them, so they would stay open forever: the first analysis of
     * the key by a site or a team resolves them instead. Each owner then opens
     * its own incident, notified to its own team, if the regression still holds.
     * An analysis without any owner (no site, no team) keeps reading those rows
     * through findOpen() as before.
     */
    private function resolveUnownedIncidents(string $site, ?int $siteId, ?int $teamId, KpiSource $source, string $metric): void
    {
        if ($siteId === null && $teamId === null) {
            return;
        }

        $resolved = BusinessKpiIncident::forOwner($site, null, null)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);

        if ($resolved > 0) {
            Log::info('KpiRegressionDetector: resolved incidents without an owner, superseded by owner-scoped detection', [
                'site' => $site,
                'source' => $source->value,
                'metric' => $metric,
                'resolved' => $resolved,
                'site_id' => $siteId,
                'team_id' => $teamId,
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────
    // Severity computation
    // ──────────────────────────────────────────────────────────

    /**
     * Percentage thresholds of the team (team override, else config).
     *
     * @return array{minor_7d: float, major_7d: float, major_30d: float}
     */
    private function thresholds(?int $teamId): array
    {
        $settings = app(TeamSettings::class);

        return [
            'minor_7d' => (float) $settings->get($teamId, 'kpi_regression_minor_7d'), // e.g. -10
            'major_7d' => (float) $settings->get($teamId, 'kpi_regression_major_7d'), // e.g. -25
            'major_30d' => (float) $settings->get($teamId, 'kpi_regression_major_30d'), // e.g. -40
        ];
    }

    /**
     * @param  array{minor_7d: float, major_7d: float, major_30d: float}  $thresholds
     */
    private function computeSeverity(
        string $metric,
        float $current,
        ?float $baseline7d,
        ?float $baseline30d,
        bool $higherIsWorse,
        array $thresholds,
    ): ?KpiRegressionSeverity {
        $minorThreshold7d = $thresholds['minor_7d'];
        $majorThreshold7d = $thresholds['major_7d'];
        $majorThreshold30d = $thresholds['major_30d'];

        $delta7d = $baseline7d !== null ? $this->deltaPct($current, $baseline7d) : null;
        $delta30d = $baseline30d !== null ? $this->deltaPct($current, $baseline30d) : null;

        // Increase is a regression for TTFB/position: negate so the same
        // negative-threshold comparisons apply. Stored incident delta_pct stays raw.
        if ($higherIsWorse) {
            // A value below the recent baseline is an improvement, whatever the longer
            // window says: the 30-day average lags behind and would flag a position
            // that just improved. A value level with the week still compares with 30 days.
            if ($baseline7d !== null && $current < $baseline7d) {
                return null;
            }

            $delta7d = $delta7d !== null ? -$delta7d : null;
            $delta30d = $delta30d !== null ? -$delta30d : null;
        }

        $major = KpiRegressionSeverity::MAJOR;
        $minor = KpiRegressionSeverity::MINOR;
        $isMajor7d = $delta7d !== null && $delta7d <= $majorThreshold7d
            && $this->clearsAbsoluteFloor($metric, $current, $baseline7d, $major);
        $isMajor30d = $delta30d !== null && $delta30d <= $majorThreshold30d
            && $this->clearsAbsoluteFloor($metric, $current, $baseline30d, $major);
        $isMinor7d = $delta7d !== null && $delta7d <= $minorThreshold7d
            && $this->clearsAbsoluteFloor($metric, $current, $baseline7d, $minor);

        if ($isMajor7d || $isMajor30d) {
            return KpiRegressionSeverity::MAJOR;
        }

        if ($isMinor7d) {
            return KpiRegressionSeverity::MINOR;
        }

        return null;
    }

    /**
     * Whether the change is large enough in absolute terms, not only in percent.
     *
     * - ttfb_p50_ms: in ms (monitoring.kpi.ttfb_min_increase_ms.<severity>). On a site
     *   answering in 60 ms, +20 ms is +33 % and nothing a visitor notices.
     * - clicks: clicks really lost over the 28 days, same minimum as a keyword drop
     *   (monitoring.keyword_tracking.drop_min_clicks_lost). 4 clicks becoming 3 is -25 %.
     *
     * Every other metric clears it.
     */
    private function clearsAbsoluteFloor(string $metric, float $current, float $baseline, KpiRegressionSeverity $severity): bool
    {
        return match ($metric) {
            'ttfb_p50_ms' => $current - $baseline >= (float) config("monitoring.kpi.ttfb_min_increase_ms.{$severity->value}", 0),
            'clicks_28d', 'bing_clicks_28d' => $baseline - $current >= (float) config('monitoring.keyword_tracking.drop_min_clicks_lost', 5),
            default => true,
        };
    }

    // ──────────────────────────────────────────────────────────
    // Confirmation over consecutive collections
    // ──────────────────────────────────────────────────────────

    /**
     * Consecutive collections a regression must hold over before an incident
     * opens: monitoring.kpi.ttfb_confirmations for TTFB, 1 for the other
     * sources (their 28-day rolling totals are already smoothed).
     */
    private function confirmationsFor(KpiSource $source): int
    {
        if ($source !== KpiSource::TTFB) {
            return 1;
        }

        return max(1, (int) config('monitoring.kpi.ttfb_confirmations', 2));
    }

    /**
     * The snapshot and the ones collected just before it for the same key,
     * latest first, up to confirmationsFor() values.
     *
     * @return array<int, float> Values keyed by snapshot id.
     */
    private function streak(string $site, ?int $siteId, KpiSnapshot $snapshot): array
    {
        $streak = [$snapshot->id => (float) $snapshot->value];
        $needed = $this->confirmationsFor($snapshot->source);

        if ($needed === 1) {
            return $streak;
        }

        $previous = KpiSnapshot::forSite($site, $siteId)
            ->where('source', $snapshot->source->value)
            ->where('metric', $snapshot->metric)
            ->where('id', '!=', $snapshot->id)
            ->where('captured_at', '<=', $snapshot->captured_at)
            ->when($snapshot->metric === 'position_28d', fn ($query) => $this->ofCurrentPositionMethod($query))
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->limit($needed - 1)
            ->pluck('value', 'id');

        foreach ($previous as $id => $value) {
            $streak[$id] = (float) $value;
        }

        return $streak;
    }

    /**
     * Severity every value of the streak reaches against the same baselines:
     * null when the streak is too short or one value is no regression, minor
     * when one of them is only minor.
     *
     * @param  array<int, float>  $streak
     * @param  array{minor_7d: float, major_7d: float, major_30d: float}  $thresholds
     */
    private function confirmedSeverity(
        array $streak,
        KpiSource $source,
        string $metric,
        ?float $baseline7d,
        ?float $baseline30d,
        bool $higherIsWorse,
        array $thresholds,
    ): ?KpiRegressionSeverity {
        if (count($streak) < $this->confirmationsFor($source)) {
            return null;
        }

        $confirmed = KpiRegressionSeverity::MAJOR;

        foreach ($streak as $value) {
            $severity = $this->computeSeverity($metric, $value, $baseline7d, $baseline30d, $higherIsWorse, $thresholds);

            if ($severity === null) {
                return null;
            }

            if ($severity === KpiRegressionSeverity::MINOR) {
                $confirmed = KpiRegressionSeverity::MINOR;
            }
        }

        return $confirmed;
    }

    // ──────────────────────────────────────────────────────────
    // Position dilution
    // ──────────────────────────────────────────────────────────

    /**
     * True when a worse position_28d is impression dilution, not a ranking loss.
     *
     * Google adding the site to many new distant queries drags the average
     * position up while traffic holds. That is not an incident when, for the
     * same site and source, EVERY window whose position baseline exists (7d
     * and/or 30d) independently looks like dilution:
     *   - the latest clicks_28d has not dropped by more than
     *     monitoring.kpi.position_dilution_max_clicks_drop_pct (default 10)
     *     versus that window's clicks baseline
     *   - AND the latest impressions_28d has increased versus that window's
     *     impressions baseline
     *
     * A 7d-only check would suppress a ranking loss that is only visible on
     * 30d (stable recent clicks, a real drop versus the longer window).
     * Missing clicks/impressions history on a window that has a position
     * baseline means we cannot tell, so the guard does not fire and the
     * position incident is raised as before. The caller only invokes this
     * when opening a new incident; an already-open position_28d incident
     * still resolves when the metric recovers.
     */
    private function isPositionDilution(
        string $site,
        ?int $siteId,
        KpiSource $source,
        string $metric,
        ?float $positionBaseline7d,
        ?float $positionBaseline30d,
    ): bool {
        if ($metric !== 'position_28d') {
            return false;
        }

        $windows = [];

        if ($positionBaseline7d !== null) {
            $windows[] = 7;
        }

        if ($positionBaseline30d !== null) {
            $windows[] = 30;
        }

        if ($windows === []) {
            return false;
        }

        $latestClicks = KpiSnapshot::latestFor($site, $source, 'clicks_28d', $siteId);
        $latestImpressions = KpiSnapshot::latestFor($site, $source, 'impressions_28d', $siteId);

        if ($latestClicks === null || $latestImpressions === null) {
            return false;
        }

        $maxClicksDropPct = (float) config('monitoring.kpi.position_dilution_max_clicks_drop_pct', 10);
        $clicksCurrent = (float) $latestClicks->value;
        $impressionsCurrent = (float) $latestImpressions->value;

        foreach ($windows as $days) {
            $clicksBaseline = $this->baseline($site, $siteId, $source, 'clicks_28d', $days, [$latestClicks->id]);
            $impressionsBaseline = $this->baseline($site, $siteId, $source, 'impressions_28d', $days, [$latestImpressions->id]);

            if ($clicksBaseline === null || $impressionsBaseline === null || $clicksBaseline <= 0.0) {
                return false;
            }

            $clicksDeltaPct = $this->deltaPct($clicksCurrent, $clicksBaseline);

            if ($clicksDeltaPct < -$maxClicksDropPct || $impressionsCurrent <= $impressionsBaseline) {
                return false;
            }
        }

        Log::info('KpiRegressionDetector: position_28d ignored as impression dilution', [
            'site' => $site,
            'source' => $source->value,
            'windows' => $windows,
            'clicks_current' => $clicksCurrent,
            'impressions_current' => $impressionsCurrent,
        ]);

        return true;
    }

    // ──────────────────────────────────────────────────────────
    // Robots leaving the window
    // ──────────────────────────────────────────────────────────

    /**
     * True when a GA4 audience decline is robots leaving the 28-day window, not visitors
     * lost: the engaged sessions (sessions × engagement rate) held while the metric fell.
     *
     * Same rule and settings as the users declines of WhatChangedService (DILUTED REFERENCE
     * NOTE), which files them INFO: without it, this detector still sent the same drop.
     * Unknown sessions or engagement rate: we cannot tell, the incident opens as before.
     */
    private function isNonHumanDecline(string $site, ?int $siteId, KpiSource $source, string $metric, float $current, ?float $baseline7d): bool
    {
        if ($source !== KpiSource::GA4 || ! in_array($metric, ['users_28d', 'sessions_28d', 'pageviews_28d'], true) || $baseline7d === null) {
            return false;
        }

        $engaged = ['now' => 1.0, 'before' => 1.0];

        foreach (['sessions_28d', 'engagement_rate_28d'] as $factor) {
            $latest = KpiSnapshot::latestFor($site, $source, $factor, $siteId);
            $before = $latest === null ? null : $this->baseline($site, $siteId, $source, $factor, 7, [$latest->id]);

            if ($before === null || $before <= 0.0) {
                return false;
            }

            $engaged['now'] *= (float) $latest->value;
            $engaged['before'] *= $before;
        }

        $engagedDeltaPct = $this->deltaPct($engaged['now'], $engaged['before']);

        return $this->deltaPct($current, $baseline7d) - $engagedDeltaPct <= -(float) config('monitoring.what_changed.traffic_change.non_human_gap_pts', 20)
            && $engagedDeltaPct > -(float) config('monitoring.what_changed.traffic_change.min_decline_pct', 30);
    }

    // ──────────────────────────────────────────────────────────
    // Reference-period volume gate
    // ──────────────────────────────────────────────────────────

    /**
     * True when the reference period is too small for a variation to mean anything
     * (Site overrides, else monitoring.seo_alert_min_impressions / seo_alert_min_users).
     *
     * GSC metrics are judged on the baseline of GSC impressions_28d, Bing metrics on
     * the one of bing_impressions_28d with the same floor, GA4 metrics on the baseline
     * of GA4 users_28d (7-day baseline, 30-day when there is none).
     * Other sources are not search/analytics volumes and are never gated. When the
     * volume reference is unknown, position/ctr are gated (no evidence of volume) and
     * the rest pass. Only applied when OPENING an incident: an open one still resolves.
     */
    private function belowAlertVolume(string $site, ?int $siteId, KpiSource $source, string $metric, ?int $teamId = null): bool
    {
        $siteModel = $teamId !== null ? Site::findByHostname($site, $teamId) : Site::findOwnerByHostname($site);

        if ($source === KpiSource::GSC || $source === KpiSource::BING) {
            $floor = $siteModel?->seoAlertMinImpressions() ?? (float) config('monitoring.seo_alert_min_impressions', 100);
            $volumeMetric = $source === KpiSource::BING ? 'bing_impressions_28d' : 'impressions_28d';
        } elseif ($source === KpiSource::GA4) {
            $floor = $siteModel?->seoAlertMinUsers() ?? (float) config('monitoring.seo_alert_min_users', 200);
            $volumeMetric = 'users_28d';
        } else {
            return false;
        }

        if ($floor <= 0.0) {
            return false;
        }

        $reference = $this->baseline($site, $siteId, $source, $volumeMetric, 7)
            ?? $this->baseline($site, $siteId, $source, $volumeMetric, 30);

        if ($reference === null) {
            return in_array($metric, ['position_28d', 'ctr_28d', 'bing_ctr_28d'], true);
        }

        if ($reference >= $floor) {
            return false;
        }

        Log::info('KpiRegressionDetector: regression ignored, reference volume below floor', [
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'reference' => $reference,
            'floor' => $floor,
        ]);

        return true;
    }

    // ──────────────────────────────────────────────────────────
    // Baseline
    // ──────────────────────────────────────────────────────────

    private function baseline(
        string $site,
        ?int $siteId,
        KpiSource $source,
        string $metric,
        int $days,
        array $excludeIds = [],
    ): ?float {
        $query = KpiSnapshot::forSite($site, $siteId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->where('captured_at', '>=', now()->subDays($days));

        if ($excludeIds !== []) {
            $query->whereNotIn('id', $excludeIds);
        }

        if ($metric === 'position_28d') {
            $this->ofCurrentPositionMethod($query);
        }

        $avg = $query->avg('value');

        return $avg !== null ? (float) $avg : null;
    }

    /**
     * position_28d used to be a mean over a filtered query pool and is now the GSC
     * site position (position_source gsc_aggregate). The two do not measure the same
     * thing, so a position is only ever compared with positions of the current method:
     * without this, the first pass after the change would raise a position incident on
     * every site. Older snapshots join again once kpis:recompute-gsc-position has
     * restored them; until then the baseline is empty and nothing is compared.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<KpiSnapshot>  $query
     */
    private function ofCurrentPositionMethod($query): void
    {
        $query->where('meta->position_source', 'gsc_aggregate');
    }

    // ──────────────────────────────────────────────────────────
    // Notification
    // ──────────────────────────────────────────────────────────

    /**
     * @param  float|null  $threshold  TTFB value (ms) the incident's severity starts at, for the wave digest.
     */
    private function sendIncidentNotification(BusinessKpiIncident $incident, ?int $teamId = null, ?float $threshold = null): void
    {
        // Scope to the team that owns the site. KpiSnapshot is site-keyed, so
        // the owner is recovered by matching the site key against Site domains.
        //
        // This used to broadcast to every active channel of every team "as a
        // first pass" — a cross-tenant leak: one team's KPI regressions were
        // pushed into every other team's Slack/Telegram/webhooks. When no site
        // matches we fail CLOSED (log, no notification) rather than fall back
        // to broadcasting.
        $ownerTeamId = $teamId ?? Site::findOwnerByHostname($incident->site)?->team_id;

        if ($ownerTeamId === null) {
            Log::warning('KpiRegressionDetector: cannot attribute this KPI key to a team; skipping notification', [
                'site' => $incident->site,
                'incident_id' => $incident->id,
            ]);

            return;
        }

        $channels = NotificationChannel::withoutGlobalScopes()
            ->where('team_id', $ownerTeamId)
            ->where('is_active', true)
            ->get();

        // A webhook wakes an agent on the other side, one run per alert: a minor
        // regression is not worth it (monitoring.kpi.minor_alerts_to_webhooks).
        if ($incident->severity === KpiRegressionSeverity::MINOR && ! config('monitoring.kpi.minor_alerts_to_webhooks', false)) {
            $channels = $channels->reject(fn (NotificationChannel $channel): bool => $channel->type === ChannelType::WEBHOOK);
        }

        // TTFB alerts reach webhooks once per collection wave, grouped
        // (flushTtfbWebhookDigest); the other channels still get each alert now.
        if ($incident->source === KpiSource::TTFB) {
            $isWebhook = fn (NotificationChannel $channel): bool => $channel->type === ChannelType::WEBHOOK;

            if ($channels->contains($isWebhook)) {
                $this->pendingTtfbWebhookAlerts[$ownerTeamId][] = ['incident' => $incident, 'threshold' => $threshold];
            }

            $channels = $channels->reject($isWebhook);
        }

        if ($channels->isEmpty()) {
            return;
        }

        // The same drop already went out through another metric or a WhatChanged insight:
        // the incident stays open, notification_sent_at stays null (nothing was sent).
        $original = $this->deduplicator->originalOfIncident($incident, $ownerTeamId);

        if ($original !== null) {
            Log::info('KpiRegressionDetector: alert not sent, same event already notified', [
                'site' => $incident->site,
                'incident_id' => $incident->id,
                'metric' => $incident->metric,
                'original' => $original['ref'],
                'original_sent_at' => $original['sent_at']->toIso8601String(),
            ]);

            return;
        }

        $deltaPct = number_format(abs((float) $incident->delta_pct), 1);
        $direction = (float) $incident->delta_pct < 0 ? 'dropped' : 'increased';
        $message = "[Business KPI] {$incident->site} — {$incident->metric} {$direction} by {$deltaPct}% ({$incident->severity->label()})";

        foreach ($channels as $channel) {
            $this->notificationService->notifyBusinessKpi($channel, $message, $incident);
        }

        $incident->markNotified();
    }

    /**
     * The TTFB (ms) at which the incident's severity starts on its baseline:
     * the percentage threshold of the team and the absolute rise in ms
     * (monitoring.kpi.ttfb_min_increase_ms) must both be cleared, so the
     * higher of the two. The 7-day baseline decides when it exists, as for
     * the incident's baseline_value.
     *
     * @param  array{minor_7d: float, major_7d: float, major_30d: float}  $thresholds
     */
    private function ttfbThreshold(KpiRegressionSeverity $severity, ?float $baseline7d, ?float $baseline30d, array $thresholds): ?float
    {
        $baseline = $baseline7d ?? $baseline30d;

        if ($baseline === null) {
            return null;
        }

        $pct = match (true) {
            $baseline7d === null => $thresholds['major_30d'],
            $severity === KpiRegressionSeverity::MAJOR => $thresholds['major_7d'],
            default => $thresholds['minor_7d'],
        };

        $byPct = $baseline * (1 + abs($pct) / 100);
        $byMs = $baseline + (float) config("monitoring.kpi.ttfb_min_increase_ms.{$severity->value}", 0);

        return round(max($byPct, $byMs), 1);
    }

    /**
     * The grouped webhook of a wave: the same top-level fields as one
     * business_kpi.regression alert (event, message, incident = the worst
     * alert), plus `count` and `alerts`, every alert of the wave, worst first.
     *
     * @param  list<array{incident: BusinessKpiIncident, threshold: float|null}>  $alerts
     * @return array<string, mixed>
     */
    private function ttfbDigestPayload(array $alerts): array
    {
        usort($alerts, fn (array $a, array $b): int => [
            $a['incident']->severity === KpiRegressionSeverity::MAJOR ? 0 : 1,
            -(float) $a['incident']->current_value,
        ] <=> [
            $b['incident']->severity === KpiRegressionSeverity::MAJOR ? 0 : 1,
            -(float) $b['incident']->current_value,
        ]);

        $count = count($alerts);
        $major = count(array_filter($alerts, fn (array $a): bool => $a['incident']->severity === KpiRegressionSeverity::MAJOR));
        $minor = $count - $major;

        return [
            'event' => 'business_kpi.regression',
            'message' => "[Business KPI] TTFB regressed on {$count} site(s) during the collection wave ({$major} major, {$minor} minor)",
            'incident' => $alerts[0]['incident']->toWebhookPayload(),
            'grouped' => true,
            'count' => $count,
            'alerts' => array_map(fn (array $a): array => $a['incident']->toWebhookPayload() + [
                'threshold_value' => $a['threshold'],
            ], $alerts),
        ];
    }

    // ──────────────────────────────────────────────────────────
    // Delta helpers
    // ──────────────────────────────────────────────────────────

    /**
     * Raw percentage change from baseline to current (positive = increase).
     */
    private function deltaPct(float $current, float $baseline): float
    {
        if ($baseline == 0.0) {
            return 0.0;
        }

        return (($current - $baseline) / abs($baseline)) * 100;
    }
}
