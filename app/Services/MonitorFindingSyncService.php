<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mirrors the findings of a /monitor run into acknowledgeable insights.
 *
 * Each run sends every finding of the sites it covers. An insight is keyed by
 * its fingerprint "<site alias>|<finding key>":
 *  - new fingerprint → created, already stamped notified_at (the /monitor
 *    report is the channel for these findings, Up never notifies them);
 *  - known fingerprint, same or lower severity → updated, acknowledgement and
 *    snooze kept;
 *  - known fingerprint, higher severity than the last stored one → updated
 *    and reopened (acknowledgement and snooze cleared);
 *  - stored fingerprint of a site in the run but absent from its findings →
 *    deleted, the same resolution rule as Up's own detectors. A finding that
 *    comes back later is a fresh, open insight.
 *
 * Sites outside the run are never touched, nor are other teams' insights.
 */
class MonitorFindingSyncService
{
    public const SOURCE = 'monitor';

    /** /monitor severities, lowest first. */
    private const SEVERITY_RANK = ['INFO' => 0, 'WARN' => 1, 'HIGH' => 2, 'CRIT' => 3];

    /** Width of the insights.fingerprint column. */
    private const FINGERPRINT_MAX_LENGTH = 191;

    /**
     * @param  array{run_id: string, sites: list<array{alias: string, domain?: string|null}>, findings: list<array<string, mixed>>}  $validated
     * @return array{created: int, updated: int, resolved: int, reopened: int, states: array<string, array{state: string, until: string|null, insight_id: int}>}
     */
    public function sync(int $teamId, array $validated): array
    {
        return DB::transaction(function () use ($teamId, $validated): array {
            $domainByAlias = [];
            foreach ($validated['sites'] as $site) {
                $domainByAlias[$site['alias']] = $site['domain'] ?? null;
            }

            $siteIdByDomain = $this->siteIdsByDomain($teamId, $domainByAlias);
            $findings = $this->highestSeverityPerFingerprint($validated['findings']);

            $existing = Insight::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('source', self::SOURCE)
                ->where('type', InsightType::MONITOR_FINDING->value)
                ->whereIn('payload->site_alias', array_keys($domainByAlias))
                ->get()
                ->keyBy('fingerprint');

            $counts = ['created' => 0, 'updated' => 0, 'resolved' => 0, 'reopened' => 0];
            $states = [];
            $kept = [];

            foreach ($findings as $fingerprint => $finding) {
                $storedFingerprint = $this->storedFingerprint($finding['site_alias'], $finding['key']);
                $domain = $domainByAlias[$finding['site_alias']] ?? null;

                $attributes = [
                    'site' => $domain ?? $finding['site_alias'],
                    'site_id' => $domain !== null ? ($siteIdByDomain[$domain] ?? null) : null,
                    'severity' => $this->insightSeverity($finding['severity'])->value,
                    'title' => Str::limit($finding['message'], 254, '…'),
                    'payload' => [
                        'code' => $finding['code'],
                        'key' => $finding['key'],
                        'site_alias' => $finding['site_alias'],
                        'monitor_severity' => $finding['severity'],
                        'message' => $finding['message'],
                        'target' => $finding['target'] ?? null,
                        'run_id' => $validated['run_id'],
                    ],
                ];

                /** @var Insight|null $insight */
                $insight = $existing->get($storedFingerprint);

                if ($insight === null) {
                    $insight = Insight::create($attributes + [
                        'team_id' => $teamId,
                        'type' => InsightType::MONITOR_FINDING->value,
                        'source' => self::SOURCE,
                        'fingerprint' => $storedFingerprint,
                        'impact_score' => 0,
                        'detected_at' => now(),
                        'notified_at' => now(),
                    ]);
                    $counts['created']++;
                } elseif ($this->rank($finding['severity']) > $this->rank($insight->payload['monitor_severity'] ?? null)) {
                    $insight->update($attributes + ['acknowledged_at' => null, 'snoozed_until' => null]);
                    $counts['reopened']++;
                } else {
                    $insight->update($attributes);
                    $counts['updated']++;
                }

                $kept[$storedFingerprint] = true;
                $states[$fingerprint] = $this->state($insight);
            }

            // Insight has no deleted event: a query delete, then the triage
            // badge cache busted by hand as the model events would have done.
            $resolvedIds = $existing
                ->reject(fn (Insight $insight, $storedFingerprint): bool => isset($kept[$storedFingerprint]))
                ->pluck('id');

            if ($resolvedIds->isNotEmpty()) {
                $counts['resolved'] = Insight::withoutGlobalScopes()->whereKey($resolvedIds)->delete();
                Cache::forget(TriageService::cacheKey($teamId));
            }

            return $counts + ['states' => $states];
        });
    }

    /**
     * One finding per fingerprint, the highest severity winning.
     *
     * @param  list<array<string, mixed>>  $findings
     * @return array<string, array<string, mixed>>
     */
    private function highestSeverityPerFingerprint(array $findings): array
    {
        $byFingerprint = [];

        foreach ($findings as $finding) {
            $fingerprint = $finding['site_alias'].'|'.$finding['key'];
            $current = $byFingerprint[$fingerprint] ?? null;

            if ($current === null || $this->rank($finding['severity']) > $this->rank($current['severity'])) {
                $byFingerprint[$fingerprint] = $finding;
            }
        }

        return $byFingerprint;
    }

    /**
     * Fingerprint as stored: the contract allows an alias of 100 characters and
     * a key of 150, more than the column holds. A longer one keeps its alias
     * (the resolution scope) and replaces the key by its hash, so it stays
     * stable from one run to the next.
     */
    private function storedFingerprint(string $alias, string $key): string
    {
        $fingerprint = $alias.'|'.$key;

        return mb_strlen($fingerprint) <= self::FINGERPRINT_MAX_LENGTH
            ? $fingerprint
            : $alias.'|sha1:'.sha1($key);
    }

    /**
     * Site ids of the team keyed by primary domain. A domain that belongs to
     * another team, or to no site, resolves to nothing.
     *
     * @param  array<string, string|null>  $domainByAlias
     * @return Collection<string, int>
     */
    private function siteIdsByDomain(int $teamId, array $domainByAlias): Collection
    {
        $domains = array_values(array_unique(array_filter($domainByAlias, fn (?string $domain): bool => $domain !== null)));

        if ($domains === []) {
            return collect();
        }

        return Site::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('primary_domain', $domains)
            ->pluck('id', 'primary_domain');
    }

    private function insightSeverity(string $monitorSeverity): InsightSeverity
    {
        return match ($monitorSeverity) {
            'CRIT', 'HIGH' => InsightSeverity::CRITICAL,
            'WARN' => InsightSeverity::WARNING,
            default => InsightSeverity::INFO,
        };
    }

    private function rank(?string $monitorSeverity): int
    {
        return self::SEVERITY_RANK[$monitorSeverity] ?? -1;
    }

    /**
     * @return array{state: string, until: string|null, insight_id: int}
     */
    private function state(Insight $insight): array
    {
        if ($insight->acknowledged_at !== null) {
            return ['state' => 'acknowledged', 'until' => null, 'insight_id' => $insight->id];
        }

        if ($insight->snoozed_until !== null && $insight->snoozed_until->isFuture()) {
            return [
                'state' => 'snoozed',
                'until' => $insight->snoozed_until->toIso8601ZuluString(),
                'insight_id' => $insight->id,
            ];
        }

        return ['state' => 'open', 'until' => null, 'insight_id' => $insight->id];
    }
}
