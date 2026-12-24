<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Backfill business_kpi_incidents.site_id and team_id from the `site` hostname key.
 *
 * Same attribution rule as the kpi_snapshots backfill (2026_11_10_230100): an incident
 * goes to a site, and to that site's team, only when exactly one site of the whole
 * instance answers to its key. With several teams owning sites, only when it was
 * detected once that site existed (detected_at >= sites.created_at): a key declared by
 * team B today may be a former domain of team A, whose incident must not move to B.
 *
 * Rows left without a site (key shared by several sites, matching no site, or older
 * than their site) get a team_id when exactly one team monitors that key with HTTP
 * monitors that have no site: those are the monitors whose KPI collection reads and
 * resolves incidents kept without a site, by team. Every other row stays NULL on both
 * columns and is logged; KpiRegressionDetector resolves it at the next collection of
 * that key by a site or a team, which then opens its own incident if the regression
 * still holds. This migration resolves and deletes nothing.
 *
 * The keys of a site are the ones of the kpi_snapshots backfill, copied rather than
 * shared so the migration does not depend on code that may change:
 *   - primary_domain as stored;
 *   - the www-stripped resolvedPrimaryDomain(), plain and through
 *     KpiCollector::siteNameFromUrl();
 *   - every hostname Site::matchesHostname() accepts: the www-stripped primary_domain,
 *     plain domains, and {locale} templates expanded over locales.
 * The key of a monitor is KpiCollector::siteNameFromUrl($monitor->url), the one the
 * collection job analyses monitors without a site under.
 *
 * Batched by id range outside a transaction, so each batch commits on its own and no
 * lock is held over the whole table. Only rows NULL on both columns are written: a
 * re-run resumes where a previous one stopped and never moves a row already attributed.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const BATCH = 10000;

    /** Keys per UPDATE, well under PostgreSQL's 65535 bind parameters. */
    private const KEYS_PER_STATEMENT = 1000;

    /** Keys named in the log, per list. */
    private const LOGGED_KEYS = 50;

    public function up(): void
    {
        $severalTeams = DB::table('sites')->distinct()->count('team_id') > 1;
        [$owners, $ambiguous] = $this->ownersByKey();

        $attachedByTeam = $this->attach($owners, $severalTeams);
        $teamOnly = $this->attachTeam($this->soleTeamByMonitorKey());

        $ambiguousRows = $this->countWithoutSite(array_keys($ambiguous));
        $olderRows = $severalTeams ? $this->countOlderThanSite($owners) : 0;
        $leftNull = DB::table('business_kpi_incidents')->whereNull('site_id')->whereNull('team_id')->count();
        $context = [
            'several_teams' => $severalTeams,
            'attached' => array_sum($attachedByTeam),
            'attached_by_team' => $attachedByTeam,
            'team_only' => $teamOnly,
            'left_null' => $leftNull,
            'left_without_site_ambiguous' => $ambiguousRows,
            'left_without_site_older_than_site' => $olderRows,
            'ambiguous_keys' => array_slice(array_map('strval', array_keys($ambiguous)), 0, self::LOGGED_KEYS),
            'unattributed_keys' => DB::table('business_kpi_incidents')
                ->whereNull('site_id')
                ->whereNull('team_id')
                ->distinct()
                ->orderBy('site')
                ->limit(self::LOGGED_KEYS)
                ->pluck('site')
                ->all(),
        ];

        if ($leftNull > 0 || $ambiguousRows > 0 || $olderRows > 0) {
            Log::warning('Business KPI incidents left without a site or a team: hostname declared by several sites, by no site, or detected before its site existed', $context);
        } else {
            Log::info('Business KPI incidents site_id and team_id backfill complete', $context);
        }
    }

    /**
     * Nothing to undo. This migration only fills NULLs; clearing them would also clear
     * rows written with an owner since, and rolling back the schema migration drops the
     * columns anyway.
     */
    public function down(): void {}

    /**
     * @return array{0: array<string, array{site_id: int, team_id: int, created_at: ?string}>, 1: array<string, true>} [key => sole owning site, ambiguous keys]
     */
    private function ownersByKey(): array
    {
        $sitesByKey = [];

        foreach (DB::table('sites')->orderBy('id')->get(['id', 'team_id', 'created_at', 'primary_domain', 'domains', 'locales', 'primary_locale']) as $site) {
            foreach ($this->keysOf($site) as $key) {
                $sitesByKey[$key][(int) $site->id] = [
                    'site_id' => (int) $site->id,
                    'team_id' => (int) $site->team_id,
                    'created_at' => $site->created_at === null ? null : (string) $site->created_at,
                ];
            }
        }

        $owners = [];
        $ambiguous = [];

        foreach ($sitesByKey as $key => $sites) {
            if (count($sites) === 1) {
                $owners[$key] = reset($sites);
            } else {
                $ambiguous[$key] = true;
            }
        }

        return [$owners, $ambiguous];
    }

    /**
     * @return list<string>
     */
    private function keysOf(object $site): array
    {
        $strip = fn (string $host): string => (string) preg_replace('/^www\./i', '', $host);
        $primary = (string) ($site->primary_domain ?? '');
        $domains = json_decode((string) ($site->domains ?? ''), true);
        $domains = is_array($domains) ? $domains : [];
        $locales = json_decode((string) ($site->locales ?? ''), true);
        $locales = is_array($locales) ? $locales : [];

        $keys = [$primary, $strip($primary)];

        // Site::resolvedPrimaryDomain()
        $template = $domains[0] ?? null;
        $resolved = is_string($template) && $site->primary_locale && str_contains($template, '{locale}')
            ? str_replace('{locale}', (string) $site->primary_locale, $template)
            : ($primary ?: (is_string($template) ? $template : ''));

        if ($resolved !== '') {
            $keys[] = $strip($resolved);

            // KpiCollector::siteNameFromUrl('https://'.$resolved)
            $host = parse_url('https://'.$resolved, PHP_URL_HOST);
            $keys[] = $strip(is_string($host) ? $host : 'https://'.$resolved);
        }

        // Site::matchesHostname()
        foreach ($domains as $pattern) {
            if (! is_string($pattern)) {
                continue;
            }

            if (! str_contains($pattern, '{locale}')) {
                $keys[] = $strip($pattern);

                continue;
            }

            foreach ($locales as $locale) {
                $keys[] = $strip(str_replace('{locale}', (string) $locale, $pattern));
            }
        }

        return array_values(array_unique(array_filter($keys, fn (string $key): bool => $key !== '')));
    }

    /**
     * Keys monitored by exactly one team through HTTP monitors without a site.
     *
     * @return array<string, int> key => team id
     */
    private function soleTeamByMonitorKey(): array
    {
        $teamsByKey = [];

        foreach (DB::table('monitors')->whereNull('site_id')->where('type', 'http')->orderBy('id')->get(['team_id', 'url']) as $monitor) {
            // KpiCollector::siteNameFromUrl($monitor->url)
            $url = (string) $monitor->url;
            $host = parse_url($url, PHP_URL_HOST);
            $key = (string) preg_replace('/^www\./i', '', is_string($host) ? $host : $url);

            if ($key !== '') {
                $teamsByKey[$key][(int) $monitor->team_id] = true;
            }
        }

        $sole = [];

        foreach ($teamsByKey as $key => $teams) {
            if (count($teams) === 1) {
                $sole[(string) $key] = (int) array_key_first($teams);
            }
        }

        return $sole;
    }

    /**
     * Attach the unowned rows of each owned key to its site and that site's team; with
     * several teams, only the rows detected once that site existed.
     *
     * @param  array<string, array{site_id: int, team_id: int, created_at: ?string}>  $owners
     * @return array<int, int> team id => rows attached
     */
    private function attach(array $owners, bool $severalTeams): array
    {
        $attached = [];
        [$minId, $maxId] = $this->idRange();

        if ($owners === [] || $minId === null) {
            return $attached;
        }

        // Fixed SQL, chosen here: no input reaches the statement text.
        $detectedSinceSite = $severalTeams ? 'AND i.detected_at >= m.created_at' : '';
        $groups = array_chunk($owners, self::KEYS_PER_STATEMENT, true);

        for ($from = $minId - 1; $from < $maxId; $from += self::BATCH) {
            foreach ($groups as $group) {
                $bindings = [];

                foreach ($group as $key => $owner) {
                    array_push($bindings, (string) $key, $owner['site_id'], $owner['team_id'], $owner['created_at']);
                }

                $values = implode(', ', array_fill(0, count($group), '(?, ?::bigint, ?::bigint, ?::timestamp)'));

                $rows = DB::select(
                    "WITH attached AS (
                         UPDATE business_kpi_incidents AS i
                         SET    site_id = m.site_id, team_id = m.team_id
                         FROM   (VALUES {$values}) AS m(site, site_id, team_id, created_at)
                         WHERE  i.site = m.site
                           AND  i.site_id IS NULL
                           AND  i.team_id IS NULL
                           AND  i.id > ?
                           AND  i.id <= ?
                           {$detectedSinceSite}
                         RETURNING i.team_id
                     )
                     SELECT team_id, count(*) AS n FROM attached GROUP BY team_id",
                    [...$bindings, $from, $from + self::BATCH],
                    useReadPdo: false,
                );

                foreach ($rows as $row) {
                    $attached[(int) $row->team_id] = ($attached[(int) $row->team_id] ?? 0) + (int) $row->n;
                }
            }
        }

        ksort($attached);

        return $attached;
    }

    /**
     * Give the rows still unowned under a key monitored by a single team that team.
     *
     * @param  array<string, int>  $teams  key => team id
     * @return int rows given a team
     */
    private function attachTeam(array $teams): int
    {
        $count = 0;
        [$minId, $maxId] = $this->idRange();

        if ($teams === [] || $minId === null) {
            return $count;
        }

        $groups = array_chunk($teams, self::KEYS_PER_STATEMENT, true);

        for ($from = $minId - 1; $from < $maxId; $from += self::BATCH) {
            foreach ($groups as $group) {
                $bindings = [];

                foreach ($group as $key => $teamId) {
                    array_push($bindings, (string) $key, $teamId);
                }

                $values = implode(', ', array_fill(0, count($group), '(?, ?::bigint)'));

                $count += (int) DB::selectOne(
                    "WITH attached AS (
                         UPDATE business_kpi_incidents AS i
                         SET    team_id = m.team_id
                         FROM   (VALUES {$values}) AS m(site, team_id)
                         WHERE  i.site = m.site
                           AND  i.site_id IS NULL
                           AND  i.team_id IS NULL
                           AND  i.id > ?
                           AND  i.id <= ?
                         RETURNING 1
                     )
                     SELECT count(*) AS n FROM attached",
                    [...$bindings, $from, $from + self::BATCH],
                    useReadPdo: false,
                )->n;
            }
        }

        return $count;
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private function idRange(): array
    {
        $minId = DB::table('business_kpi_incidents')->min('id');
        $maxId = DB::table('business_kpi_incidents')->max('id');

        return [$minId === null ? null : (int) $minId, $maxId === null ? null : (int) $maxId];
    }

    /**
     * Rows without a site under an owned key that were detected before their site
     * existed (or whose site has no creation date): the ones attach() leaves out with
     * several teams.
     *
     * @param  array<string, array{site_id: int, team_id: int, created_at: ?string}>  $owners
     */
    private function countOlderThanSite(array $owners): int
    {
        $count = 0;

        foreach (array_chunk($owners, self::KEYS_PER_STATEMENT, true) as $group) {
            $bindings = [];

            foreach ($group as $key => $owner) {
                array_push($bindings, (string) $key, $owner['created_at']);
            }

            $values = implode(', ', array_fill(0, count($group), '(?, ?::timestamp)'));

            $count += (int) DB::selectOne(
                "SELECT count(*) AS n
                 FROM   business_kpi_incidents AS i
                 JOIN   (VALUES {$values}) AS m(site, created_at) ON i.site = m.site
                 WHERE  i.site_id IS NULL
                   AND  (i.detected_at >= m.created_at) IS NOT TRUE",
                $bindings,
            )->n;
        }

        return $count;
    }

    /**
     * @param  list<string|int>  $keys
     */
    private function countWithoutSite(array $keys): int
    {
        $count = 0;

        foreach (array_chunk($keys, self::KEYS_PER_STATEMENT) as $chunk) {
            $count += DB::table('business_kpi_incidents')
                ->whereNull('site_id')
                ->whereIn('site', array_map('strval', $chunk))
                ->count();
        }

        return $count;
    }
};
