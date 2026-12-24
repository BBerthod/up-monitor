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
 * Findings of one site that share a code and appear in the same run have one cause
 * (07/12: four image sitemaps of a site gone at once made four inbox lines). They
 * make one insight, fingerprinted by the first of them, that lists them all in
 * payload.members. One that appears in a later run gets its own insight, so a new
 * problem is never hidden in a group already acknowledged or snoozed. Insights
 * stored one by one before that rule stay as they are.
 *
 * Each run sends every finding of the sites it covers. An insight is keyed by
 * its fingerprint "<site alias>|<finding key>", or by those of its members:
 *  - new fingerprint → created, already stamped notified_at (the /monitor
 *    report is the channel for these findings, Up never notifies them);
 *  - known fingerprint, same or lower severity → updated, acknowledgement and
 *    snooze kept;
 *  - known fingerprint, higher severity than the last stored one → updated
 *    and reopened (acknowledgement and snooze cleared);
 *  - insight of a site in the run with none of its findings left →
 *    deleted, the same resolution rule as Up's own detectors. A finding that
 *    comes back later is a fresh, open insight.
 *
 * Findings that relay one of Up's own insights are ignored, so Up never imports
 * its alerts back; any such insight already stored is deleted as absent.
 *
 * Sites outside the run are never touched, nor are other teams' insights.
 */
class MonitorFindingSyncService
{
    public const SOURCE = 'monitor';

    /** /monitor severities, lowest first. */
    private const SEVERITY_RANK = ['INFO' => 0, 'WARN' => 1, 'HIGH' => 2, 'CRIT' => 3];

    /** /monitor code of a finding that repeats a critical insight read from Up. */
    private const RELAYED_INSIGHT_CODE = 'up_insight_critical';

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
            $findings = $this->highestSeverityPerFingerprint(array_filter(
                $validated['findings'],
                fn (array $finding): bool => $finding['code'] !== self::RELAYED_INSIGHT_CODE,
            ));

            $existing = Insight::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('source', self::SOURCE)
                ->where('type', InsightType::MONITOR_FINDING->value)
                ->whereIn('payload->site_alias', array_keys($domainByAlias))
                ->orderBy('id')
                ->get();
            $insightByFingerprint = $this->insightByFingerprint($existing);

            $counts = ['created' => 0, 'updated' => 0, 'resolved' => 0, 'reopened' => 0];
            $states = [];
            $kept = [];

            foreach ($this->groups($findings, $insightByFingerprint) as $group) {
                /** @var array<string, array<string, mixed>> $members */
                $members = $group['findings'];
                /** @var Insight|null $insight */
                $insight = $group['insight'];

                $finding = $this->worst($members);
                $domain = $domainByAlias[$finding['site_alias']] ?? null;

                $attributes = [
                    'site' => $domain ?? $finding['site_alias'],
                    'site_id' => $domain !== null ? ($siteIdByDomain[$domain] ?? null) : null,
                    'severity' => $this->insightSeverity($finding['severity'])->value,
                    'title' => $this->title($finding, $members),
                    'payload' => [
                        'code' => $finding['code'],
                        'key' => $finding['key'],
                        'site_alias' => $finding['site_alias'],
                        'monitor_severity' => $finding['severity'],
                        'message' => $finding['message'],
                        'target' => $finding['target'] ?? null,
                        'run_id' => $validated['run_id'],
                    ] + $this->memberPayload($members, $insight),
                ];

                if ($insight === null) {
                    $insight = Insight::create($attributes + [
                        'team_id' => $teamId,
                        'type' => InsightType::MONITOR_FINDING->value,
                        'source' => self::SOURCE,
                        'fingerprint' => $this->storedFingerprint($finding['site_alias'], reset($members)['key']),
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

                $kept[$insight->id] = true;
                foreach (array_keys($members) as $fingerprint) {
                    $states[$fingerprint] = $this->state($insight);
                }
            }

            // Insight has no deleted event: a query delete, then the triage
            // badge cache busted by hand as the model events would have done.
            $resolvedIds = $existing
                ->reject(fn (Insight $insight): bool => isset($kept[$insight->id]))
                ->pluck('id');

            if ($resolvedIds->isNotEmpty()) {
                $counts['resolved'] = Insight::withoutGlobalScopes()->whereKey($resolvedIds)->delete();
                Cache::forget(TriageService::cacheKey($teamId));
            }

            return $counts + ['states' => $states];
        });
    }

    /**
     * Stored insights by the fingerprint of each finding they stand for. The first
     * insight that holds a fingerprint keeps it.
     *
     * @param  Collection<int, Insight>  $insights
     * @return array<string, Insight>
     */
    private function insightByFingerprint(Collection $insights): array
    {
        $byFingerprint = [];

        foreach ($insights as $insight) {
            $byFingerprint[$insight->fingerprint] ??= $insight;

            foreach ($insight->payload['members'] ?? [] as $member) {
                $byFingerprint[$this->storedFingerprint($insight->payload['site_alias'], $member['key'])] ??= $insight;
            }
        }

        return $byFingerprint;
    }

    /**
     * The findings of the run by insight: those of a stored insight together, and the
     * new ones by site and code.
     *
     * @param  array<string, array<string, mixed>>  $findings
     * @param  array<string, Insight>  $insightByFingerprint
     * @return array<string, array{insight: Insight|null, findings: array<string, array<string, mixed>>}>
     */
    private function groups(array $findings, array $insightByFingerprint): array
    {
        $groups = [];

        foreach ($findings as $fingerprint => $finding) {
            $insight = $insightByFingerprint[$this->storedFingerprint($finding['site_alias'], $finding['key'])] ?? null;
            $group = $insight !== null ? 'insight:'.$insight->id : 'new:'.$finding['site_alias'].'|'.$finding['code'];

            $groups[$group]['insight'] = $insight;
            $groups[$group]['findings'][$fingerprint] = $finding;
        }

        return $groups;
    }

    /**
     * The most severe finding of a group, the first one on a tie.
     *
     * @param  array<string, array<string, mixed>>  $members
     * @return array<string, mixed>
     */
    private function worst(array $members): array
    {
        return array_reduce(
            $members,
            fn (?array $worst, array $finding): array => $worst === null || $this->rank($finding['severity']) > $this->rank($worst['severity'])
                ? $finding
                : $worst,
        );
    }

    /**
     * The message of the most severe finding, followed by the number of the others.
     *
     * @param  array<string, mixed>  $finding
     * @param  array<string, array<string, mixed>>  $members
     */
    private function title(array $finding, array $members): string
    {
        $others = count($members) - 1;
        $suffix = $others > 0 ? " (+{$others})" : '';

        return Str::limit($finding['message'], 254 - mb_strlen($suffix), '…').$suffix;
    }

    /**
     * The findings of a group. Kept once a group exists, even down to one finding, so
     * the insight is still found under a key that is not its fingerprint.
     *
     * @param  array<string, array<string, mixed>>  $members
     * @return array{members?: list<array{key: string, target: string|null, message: string}>}
     */
    private function memberPayload(array $members, ?Insight $insight): array
    {
        if (count($members) === 1 && ! isset($insight?->payload['members'])) {
            return [];
        }

        return ['members' => array_values(array_map(fn (array $finding): array => [
            'key' => $finding['key'],
            'target' => $finding['target'] ?? null,
            'message' => $finding['message'],
        ], $members))];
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
