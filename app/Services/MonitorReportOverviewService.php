<?php

namespace App\Services;

use App\Models\MonitorReport;
use App\Models\Site;

/**
 * Builds the Inertia props of the "Monitor reports" pages.
 *
 * Everything goes through MonitorReport / Site, whose global team scope keeps
 * another team's rows out. A "full" run is a report whose scope is
 * `organization`; any other scope is a partial run (one or a few sites).
 */
class MonitorReportOverviewService
{
    public const PERIODS = [30, 90, 400];

    public const DEFAULT_PERIOD = 90;

    private const GRID_RUNS = 30;

    private const LIST_LIMIT = 100;

    private const FULL_SCOPE = 'organization';

    /** Order of a site status in the grid: worst first, unknown ones after warn. */
    private const STATUS_RANK = ['crit' => 0, 'high' => 1, 'warn' => 2, 'ok' => 4];

    /** Todo severities, most severe first; anything else sorts after. */
    private const SEVERITY_RANK = ['CRIT' => 0, 'HIGH' => 1];

    private const SUMMARY_COLUMNS = [
        'id', 'run_id', 'run_at', 'scope', 'organization', 'verdict', 'counts', 'artifact_url',
    ];

    /** Anything but 30, 90 or 400 falls back to 90. */
    public function normalizePeriod(mixed $days): int
    {
        $days = (int) $days;

        return in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_PERIOD;
    }

    /**
     * @return array<string, mixed>
     */
    public function index(int $days): array
    {
        $since = now()->subDays($days);

        // The payload column is never loaded for the trend and list queries. The
        // latest run alone carries it, to compute its changes; summary() drops it.
        $latest = MonitorReport::query()
            ->select([...self::SUMMARY_COLUMNS, 'payload'])
            ->where('scope', self::FULL_SCOPE)
            ->orderByDesc('run_at')
            ->orderByDesc('id')
            ->first();

        $trend = MonitorReport::query()
            ->select(['id', 'run_at', 'counts'])
            ->where('scope', self::FULL_SCOPE)
            ->where('run_at', '>=', $since)
            ->orderBy('run_at')
            ->orderBy('id')
            ->get()
            ->map(fn (MonitorReport $report): array => [
                'id' => $report->id,
                'run_at' => $report->run_at->toIso8601String(),
                'counts' => $this->counts($report->counts),
            ])
            ->all();

        $reports = MonitorReport::query()
            ->select(self::SUMMARY_COLUMNS)
            ->selectRaw('COALESCE(jsonb_array_length(site_aliases), 0) as site_count')
            ->where('run_at', '>=', $since)
            ->orderByDesc('run_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (MonitorReport $report): array => $this->summary($report) + [
                'site_count' => (int) $report->getAttribute('site_count'),
            ])
            ->all();

        return [
            'days' => $days,
            'latest' => $latest === null ? null : $this->summary($latest),
            'changes' => $latest === null ? null : $this->changesFor($latest),
            'trend' => $trend,
            'grid' => $this->grid($since),
            'reports' => $reports,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(MonitorReport $report): array
    {
        $sites = collect($report->payload['sites'] ?? [])->filter(fn (mixed $site): bool => is_array($site))->values();
        $siteIds = $this->siteIds($sites->pluck('alias')->filter(fn (mixed $alias): bool => is_string($alias))->all());
        $previous = $this->neighbourModel($report, '<', true);

        return [
            'report' => $this->summary($report) + [
                'todo' => collect($report->payload['todo'] ?? [])
                    ->filter(fn (mixed $item): bool => is_array($item))
                    ->map(fn (array $item): array => [
                        'site' => $item['site'] ?? null,
                        'severity' => $item['severity'] ?? null,
                        'code' => $item['code'] ?? null,
                        'title' => $item['title'] ?? null,
                        'status' => $item['status'] ?? null,
                    ])
                    ->values()
                    ->all(),
                'sites' => $sites
                    ->map(fn (array $site): array => [
                        'alias' => (string) ($site['alias'] ?? ''),
                        'site_id' => $siteIds[$site['alias'] ?? ''] ?? null,
                        'status' => $site['status'] ?? null,
                        'counts' => $this->counts($site['counts'] ?? null),
                        // Free-form bag stored as received (search_clicks_28d, bing_clicks_28d, ...).
                        'metrics' => is_array($site['metrics'] ?? null) ? $site['metrics'] : null,
                    ])
                    ->all(),
            ],
            'changes' => $this->compare($report, $previous),
            'previous' => $this->reference($previous),
            'next' => $this->neighbour($report, '>'),
        ];
    }

    /**
     * What is new and what is resolved since the previous run of the same scope
     * (same team, thanks to the global scope). Null when there is no such run.
     * `$report` must carry its payload.
     *
     * @return array{previous: array{id: int, run_at: string}, new: list<array<string, mixed>>, resolved: list<array<string, mixed>>, unchanged_count: int}|null
     */
    public function changesFor(MonitorReport $report): ?array
    {
        return $this->compare($report, $this->neighbourModel($report, '<', true));
    }

    /**
     * Todo entries have no id: one is identified by site + code + title, each
     * trimmed, lower-cased and with whitespace collapsed. Titles are compared as
     * written (digits included): a changing counter shows as one resolved plus
     * one new rather than hiding a real change. A severity change is ignored.
     * A site listed in `sites` by only one of the two runs was out of scope for
     * the other: its entries are left out of the comparison.
     *
     * @return array{previous: array{id: int, run_at: string}, new: list<array<string, mixed>>, resolved: list<array<string, mixed>>, unchanged_count: int}|null
     */
    private function compare(MonitorReport $report, ?MonitorReport $previous): ?array
    {
        if ($previous === null) {
            return null;
        }

        $currentAliases = $this->aliases($report);
        $previousAliases = $this->aliases($previous);
        $inScope = fn (?string $site): bool => $site === null
            || (($currentAliases === [] || in_array($site, $currentAliases, true))
                && ($previousAliases === [] || in_array($site, $previousAliases, true)));

        $current = $this->entries($report, $inScope);
        $before = $this->entries($previous, $inScope);

        return [
            'previous' => $this->reference($previous),
            'new' => $this->sortEntries(array_diff_key($current, $before)),
            'resolved' => $this->sortEntries(array_diff_key($before, $current)),
            'unchanged_count' => count(array_intersect_key($current, $before)),
        ];
    }

    /**
     * key => entry, one per key; a duplicate keeps its most severe copy.
     *
     * @param  \Closure(?string): bool  $inScope
     * @return array<string, array{site: ?string, severity: string, code: ?string, title: string}>
     */
    private function entries(MonitorReport $report, \Closure $inScope): array
    {
        $entries = [];

        foreach ($report->payload['todo'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $entry = [
                'site' => is_string($item['site'] ?? null) ? $item['site'] : null,
                'severity' => is_string($item['severity'] ?? null) ? $item['severity'] : '',
                'code' => is_string($item['code'] ?? null) ? $item['code'] : null,
                'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
            ];

            if (! $inScope($entry['site'])) {
                continue;
            }

            $key = implode("\x1f", [
                $this->normalize($entry['site']),
                $this->normalize($entry['code']),
                $this->normalize($entry['title']),
            ]);

            if (! isset($entries[$key]) || $this->severityRank($entry['severity']) < $this->severityRank($entries[$key]['severity'])) {
                $entries[$key] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Most severe first, then site, then title.
     *
     * @param  array<string, array{site: ?string, severity: string, code: ?string, title: string}>  $entries
     * @return list<array{site: ?string, severity: string, code: ?string, title: string}>
     */
    private function sortEntries(array $entries): array
    {
        $entries = array_values($entries);

        usort($entries, fn (array $a, array $b): int => [$this->severityRank($a['severity']), $a['site'] ?? '', $a['title']]
            <=> [$this->severityRank($b['severity']), $b['site'] ?? '', $b['title']]);

        return $entries;
    }

    private function severityRank(string $severity): int
    {
        return self::SEVERITY_RANK[strtoupper($severity)] ?? count(self::SEVERITY_RANK);
    }

    private function normalize(?string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $value)));
    }

    /**
     * @return list<string>
     */
    private function aliases(MonitorReport $report): array
    {
        $aliases = [];

        foreach ($report->payload['sites'] ?? [] as $site) {
            if (is_array($site) && is_string($site['alias'] ?? null)) {
                $aliases[] = $site['alias'];
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * One row per alias seen in the last full runs of the period, one status per run.
     *
     * @return array{runs: list<array<string, mixed>>, sites: list<array<string, mixed>>}
     */
    private function grid(\DateTimeInterface $since): array
    {
        // Newest 30 runs, flipped back to oldest first. The payload is only read here.
        $runs = MonitorReport::query()
            ->select(['id', 'run_at', 'payload'])
            ->where('scope', self::FULL_SCOPE)
            ->where('run_at', '>=', $since)
            ->orderByDesc('run_at')
            ->orderByDesc('id')
            ->limit(self::GRID_RUNS)
            ->get()
            ->reverse()
            ->values();

        // alias => [run index => status]
        $byAlias = [];

        foreach ($runs as $index => $run) {
            foreach ($run->payload['sites'] ?? [] as $site) {
                if (is_array($site) && is_string($site['alias'] ?? null)) {
                    $byAlias[$site['alias']][$index] = $site['status'] ?? null;
                }
            }
        }

        $siteIds = $this->siteIds(array_map('strval', array_keys($byAlias)));
        $last = $runs->count() - 1;

        $rows = collect($byAlias)->map(function (array $found, int|string $alias) use ($runs, $siteIds): array {
            $statuses = [];

            for ($index = 0; $index < $runs->count(); $index++) {
                $statuses[] = $found[$index] ?? null;
            }

            return [
                'alias' => (string) $alias,
                'site_id' => $siteIds[(string) $alias] ?? null,
                'statuses' => $statuses,
            ];
        });

        $sites = $rows->values()->all();

        usort($sites, fn (array $a, array $b): int => [$this->rank($a['statuses'][$last] ?? null), $a['alias']]
            <=> [$this->rank($b['statuses'][$last] ?? null), $b['alias']]);

        return [
            'runs' => $runs->map(fn (MonitorReport $run): array => [
                'id' => $run->id,
                'run_at' => $run->run_at->toIso8601String(),
            ])->all(),
            'sites' => $sites,
        ];
    }

    private function rank(?string $status): int
    {
        if ($status === null) {
            return 5;
        }

        return self::STATUS_RANK[$status] ?? 3;
    }

    /**
     * Previous (`<`) or next (`>`) run of the same scope, by strict run_at.
     *
     * @return array{id: int, run_at: string}|null
     */
    private function neighbour(MonitorReport $report, string $operator): ?array
    {
        return $this->reference($this->neighbourModel($report, $operator));
    }

    private function neighbourModel(MonitorReport $report, string $operator, bool $withPayload = false): ?MonitorReport
    {
        $direction = $operator === '<' ? 'desc' : 'asc';

        return MonitorReport::query()
            ->select($withPayload ? ['id', 'run_at', 'payload'] : ['id', 'run_at'])
            ->where('scope', $report->scope)
            ->where('run_at', $operator, $report->run_at)
            ->orderBy('run_at', $direction)
            ->orderBy('id', $direction)
            ->first();
    }

    /**
     * @return array{id: int, run_at: string}|null
     */
    private function reference(?MonitorReport $report): ?array
    {
        return $report === null ? null : [
            'id' => $report->id,
            'run_at' => $report->run_at->toIso8601String(),
        ];
    }

    /**
     * alias => id of the team's Site, in one query.
     *
     * @param  list<string>  $aliases
     * @return array<string, int>
     */
    private function siteIds(array $aliases): array
    {
        if ($aliases === []) {
            return [];
        }

        return Site::query()
            ->whereIn('alias', array_values(array_unique($aliases)))
            ->pluck('id', 'alias')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(MonitorReport $report): array
    {
        return [
            'id' => $report->id,
            'run_id' => $report->run_id,
            'run_at' => $report->run_at->toIso8601String(),
            'scope' => $report->scope,
            'organization' => $report->organization,
            'verdict' => $report->verdict,
            'counts' => $this->counts($report->counts),
            'artifact_url' => $report->artifact_url,
        ];
    }

    /**
     * @return array{crit: int, high: int, warn: int, info: int}
     */
    private function counts(mixed $counts): array
    {
        $counts = is_array($counts) ? $counts : [];

        return [
            'crit' => (int) ($counts['crit'] ?? 0),
            'high' => (int) ($counts['high'] ?? 0),
            'warn' => (int) ($counts['warn'] ?? 0),
            'info' => (int) ($counts['info'] ?? 0),
        ];
    }
}
