<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\Insight;
use App\Models\NotificationChannel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tells whether a decline about to be sent repeats one already sent.
 *
 * One drop of a site shows in several metrics (clicks, position, CTR...) and in two
 * detectors (WhatChangedService insights, KpiRegressionDetector incidents): each used
 * to send its own alert. Declines are grouped in families, and a finding is a
 * duplicate when another finding of the same family and the same site is still open,
 * was really sent at most WINDOW_DAYS ago, and is at least as severe.
 *
 * Detection is untouched: duplicates stay stored and visible, only the sending stops.
 *
 * The /monitor findings on GSC drops belong to the google family. Those written by
 * MonitorFindingSyncService (they carry a fingerprint) are stamped notified_at at
 * creation although Up never sends them: they silence nothing.
 */
class TrendAlertDeduplicator
{
    public const GOOGLE = 'google';

    public const BING = 'bing';

    public const AUDIENCE = 'audience';

    /**
     * Payload key of an insight whose notified_at was copied from the finding it
     * repeats: it was never sent itself, so it silences nothing.
     */
    public const DUPLICATE_KEY = 'alert_duplicate_of';

    /** Every metric of the families is a 28-day rolling figure: past that, a drop is a new event. */
    private const WINDOW_DAYS = 28;

    /** Metrics of each family, by KpiSource. Anything else is never deduplicated. */
    private const FAMILIES = [
        KpiSource::GSC->value => [self::GOOGLE, ['clicks_28d', 'impressions_28d', 'ctr_28d', 'position_28d']],
        KpiSource::BING->value => [self::BING, ['bing_clicks_28d', 'bing_impressions_28d', 'bing_ctr_28d']],
        KpiSource::GA4->value => [self::AUDIENCE, ['users_28d', 'sessions_28d', 'pageviews_28d']],
    ];

    private const INSIGHT_TYPES = [
        InsightType::TRAFFIC_CHANGE,
        InsightType::POSITION_CHANGE,
        InsightType::CTR_CHANGE,
    ];

    /** Codes of the MONITOR_FINDING insights that report a decline of a family. */
    private const FINDING_CODES = [
        'gsc_clicks_drop' => self::GOOGLE,
        'gsc_impressions_drop' => self::GOOGLE,
    ];

    /** Channel types SendBusinessKpiNotification really delivers to; it only logs for the others. */
    private const KPI_CHANNEL_TYPES = [ChannelType::SLACK, ChannelType::DISCORD, ChannelType::WEBHOOK];

    public static function family(?string $source, ?string $metric): ?string
    {
        [$family, $metrics] = self::FAMILIES[$source] ?? [null, []];

        return in_array($metric, $metrics, true) ? $family : null;
    }

    /**
     * Family of a decline insight; null for a rise and for the insights without a
     * metric (core update, broken GA4 tag), which are other events.
     */
    public static function insightFamily(Insight $insight): ?string
    {
        if ($insight->type === InsightType::MONITOR_FINDING) {
            return self::FINDING_CODES[$insight->payload['code'] ?? null] ?? null;
        }

        if (! in_array($insight->type, self::INSIGHT_TYPES, true) || ($insight->payload['direction'] ?? null) !== 'decline') {
            return null;
        }

        return self::family($insight->payload['source'] ?? null, $insight->payload['metric'] ?? null);
    }

    /** Same family and same site, within one team: the key shared by the insights of one event. */
    public static function eventKey(Insight $insight): ?string
    {
        $family = self::insightFamily($insight);

        return $family === null ? null : $family.'|'.self::siteKey($insight);
    }

    private static function siteKey(Insight $insight): string
    {
        return (string) ($insight->site_id ?? 'host:'.$insight->site);
    }

    /**
     * The finding already sent that this insight repeats. A CRITICAL never is a duplicate.
     *
     * @return array{ref: string, sent_at: CarbonInterface}|null
     */
    public function originalOfInsight(Insight $insight): ?array
    {
        $family = self::insightFamily($insight);

        if ($family === null || $insight->severity === InsightSeverity::CRITICAL) {
            return null;
        }

        return $this->original($family, $insight->team_id, $insight->site_id, $insight->site, KpiRegressionSeverity::MAJOR);
    }

    /**
     * The finding already sent that this incident repeats.
     *
     * @param  int  $teamId  Team the incident is notified to.
     * @return array{ref: string, sent_at: CarbonInterface}|null
     */
    public function originalOfIncident(BusinessKpiIncident $incident, int $teamId): ?array
    {
        $family = self::family($incident->source->value, $incident->metric);

        return $family === null
            ? null
            : $this->original($family, $teamId, $incident->site_id, $incident->site, $incident->severity);
    }

    /**
     * Latest sent finding of the family for this site. A WARNING insight weighs as much
     * as a MAJOR incident; a MINOR one only silences another MINOR.
     *
     * @return array{ref: string, sent_at: CarbonInterface}|null
     */
    private function original(string $family, int $teamId, ?int $siteId, string $site, KpiRegressionSeverity $severity): ?array
    {
        $since = now()->subDays(self::WINDOW_DAYS);

        $insights = Insight::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('type', [...self::INSIGHT_TYPES, InsightType::MONITOR_FINDING])
            ->whereIn('severity', [InsightSeverity::WARNING, InsightSeverity::CRITICAL])
            ->whereNull('acknowledged_at')
            ->where('notified_at', '>=', $since)
            ->tap(fn (Builder $query) => $this->ofSite($query, $siteId, $site))
            ->get()
            ->filter(fn (Insight $insight): bool => self::insightFamily($insight) === $family
                && ! isset($insight->payload[self::DUPLICATE_KEY])
                && ! ($insight->type === InsightType::MONITOR_FINDING && $insight->fingerprint !== null))
            ->map(fn (Insight $insight): array => ['ref' => 'insight:'.$insight->id, 'sent_at' => $insight->notified_at]);

        $incidents = BusinessKpiIncident::query()
            // An incident of a site may carry no team; a site belongs to one team only.
            ->where(fn (Builder $query) => $query
                ->where('team_id', $teamId)
                ->when($siteId !== null, fn (Builder $query) => $query->orWhereNull('team_id')))
            ->active()
            ->where('notification_sent_at', '>=', $since)
            ->when($severity === KpiRegressionSeverity::MAJOR, fn (Builder $query) => $query->where('severity', $severity))
            ->tap(fn (Builder $query) => $this->ofSite($query, $siteId, $site))
            ->get()
            ->filter(fn (BusinessKpiIncident $incident): bool => self::family($incident->source->value, $incident->metric) === $family)
            ->map(fn (BusinessKpiIncident $incident): array => ['ref' => 'business_kpi_incident:'.$incident->id, 'sent_at' => $incident->notification_sent_at]);

        if ($incidents->isNotEmpty() && ! $this->deliversKpiAlerts($teamId)) {
            $incidents = $incidents->take(0);
        }

        return collect([...$insights, ...$incidents])->sortByDesc('sent_at')->first();
    }

    /** A hostname is free text: it only identifies a finding written without a site. */
    private function ofSite(Builder $query, ?int $siteId, string $site): void
    {
        $siteId !== null
            ? $query->where('site_id', $siteId)
            : $query->whereNull('site_id')->where('site', $site);
    }

    /** notification_sent_at is stamped even when every channel of the team only logs the alert. */
    private function deliversKpiAlerts(int $teamId): bool
    {
        return NotificationChannel::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('is_active', true)
            ->whereIn('type', self::KPI_CHANNEL_TYPES)
            ->exists();
    }
}
