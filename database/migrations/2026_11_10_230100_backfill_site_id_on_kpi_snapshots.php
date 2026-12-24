<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Backfill kpi_snapshots.site_id from the `site` hostname key.
 *
 * A row goes to a site only when exactly one site of the whole instance answers to
 * its key. When several do (two teams declaring the same domain, or two sites of one
 * team), nobody can tell which one the row was collected for: it stays NULL, and a
 * NULL row is served to no site. Keys matching no site (monitors without a site,
 * former domains) stay NULL too.
 *
 * A key declared by one site proves a declaration, not where the row came from: on an
 * instance where several teams own sites, team B may declare today a hostname that
 * team A collected under before (a former domain of A, a deleted site of A, a monitor
 * of A without a site). There a row is attached only when it was captured once its
 * site existed (captured_at >= sites.created_at); older rows stay NULL and are counted.
 * With a single team owning sites no row can cross teams, and the history collected
 * before the site record was created stays attached.
 *
 * The final log lists, per team, how many keys and rows were attributed (at most 50
 * keys named in all), so the operator can review the attribution.
 *
 * The keys of a site are the ones the code used before site_id existed, kept as plain
 * code so the migration does not depend on models that may change:
 *   - primary_domain as stored (AdSense, CrUX and Amazon writers, SiteKpiHistoryService);
 *   - the www-stripped resolvedPrimaryDomain(), plain and through
 *     KpiCollector::siteNameFromUrl() (GSC, GA4, Bing, TTFB and health_score writers,
 *     SiteResource, cockpit, KPI & Trends, report);
 *   - every hostname Site::matchesHostname() accepts: the www-stripped primary_domain,
 *     plain domains, and {locale} templates expanded over locales.
 *
 * Batched by id range outside a transaction, so each batch commits on its own and no
 * lock is held over the whole table. Only NULL rows are written: a re-run resumes where
 * a previous one stopped and never moves a row already attributed.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const BATCH = 10000;

    /** Keys per UPDATE, well under PostgreSQL's 65535 bind parameters. */
    private const KEYS_PER_STATEMENT = 1000;

    /** Keys named in the log, over all teams. */
    private const LOGGED_KEYS = 50;

    public function up(): void
    {
        $severalTeams = DB::table('sites')->distinct()->count('team_id') > 1;
        [$owners, $ambiguous] = $this->ownersByKey();

        $attributed = $this->attach($owners, $severalTeams);

        $ambiguousRows = $this->countNull(array_keys($ambiguous));
        $olderRows = $severalTeams ? $this->countOlderThanSite($owners) : 0;
        $context = [
            'several_teams' => $severalTeams,
            'left_null_ambiguous' => $ambiguousRows,
            'left_null_older_than_site' => $olderRows,
            'left_null_total' => DB::table('kpi_snapshots')->whereNull('site_id')->count(),
            'ambiguous_keys' => array_slice(array_map('strval', array_keys($ambiguous)), 0, self::LOGGED_KEYS),
            'attributed_by_team' => $this->attributionByTeam($owners, $attributed),
        ];

        if ($ambiguousRows > 0 || $olderRows > 0) {
            Log::warning('KPI snapshots left without a site: hostname declared by several sites, or captured before its site existed', $context);
        } else {
            Log::info('KPI snapshots site_id backfill complete', $context);
        }
    }

    /**
     * Nothing to undo. This migration only fills NULLs; clearing them would also clear
     * rows written with a site_id since, and rolling back the schema migration drops the
     * column anyway.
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
     * Attach the NULL rows of each owned key to its site; with several teams, only the
     * rows captured once that site existed.
     *
     * @param  array<string, array{site_id: int, team_id: int, created_at: ?string}>  $owners
     * @return array<string, int> key => rows attributed
     */
    private function attach(array $owners, bool $severalTeams): array
    {
        $attributed = [];
        $minId = DB::table('kpi_snapshots')->min('id');
        $maxId = DB::table('kpi_snapshots')->max('id');

        if ($owners === [] || $minId === null) {
            return $attributed;
        }

        // Fixed SQL, chosen here: no input reaches the statement text.
        $capturedSinceSite = $severalTeams ? 'AND k.captured_at >= m.created_at' : '';
        $groups = array_chunk($owners, self::KEYS_PER_STATEMENT, true);

        for ($from = (int) $minId - 1; $from < (int) $maxId; $from += self::BATCH) {
            foreach ($groups as $group) {
                $bindings = [];

                foreach ($group as $key => $owner) {
                    array_push($bindings, (string) $key, $owner['site_id'], $owner['created_at']);
                }

                $values = implode(', ', array_fill(0, count($group), '(?, ?::bigint, ?::timestamp)'));

                $rows = DB::select(
                    "WITH attached AS (
                         UPDATE kpi_snapshots AS k
                         SET    site_id = m.site_id
                         FROM   (VALUES {$values}) AS m(site, site_id, created_at)
                         WHERE  k.site = m.site
                           AND  k.site_id IS NULL
                           AND  k.id > ?
                           AND  k.id <= ?
                           {$capturedSinceSite}
                         RETURNING k.site
                     )
                     SELECT site, count(*) AS n FROM attached GROUP BY site",
                    [...$bindings, $from, $from + self::BATCH],
                    useReadPdo: false,
                );

                foreach ($rows as $row) {
                    $attributed[(string) $row->site] = ($attributed[(string) $row->site] ?? 0) + (int) $row->n;
                }
            }
        }

        return $attributed;
    }

    /**
     * NULL rows under an owned key that were captured before their site existed (or
     * whose site has no creation date): the ones attach() leaves out with several teams.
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
                 FROM   kpi_snapshots AS k
                 JOIN   (VALUES {$values}) AS m(site, created_at) ON k.site = m.site
                 WHERE  k.site_id IS NULL
                   AND  (k.captured_at >= m.created_at) IS NOT TRUE",
                $bindings,
            )->n;
        }

        return $count;
    }

    /**
     * Per team: how many keys and rows were attributed, naming at most LOGGED_KEYS keys
     * over all teams, the busiest first.
     *
     * @param  array<string, array{site_id: int, team_id: int, created_at: ?string}>  $owners
     * @param  array<string, int>  $attributed
     * @return array<int, array{keys: int, rows: int, named_keys: array<string, int>}>
     */
    private function attributionByTeam(array $owners, array $attributed): array
    {
        arsort($attributed);
        $report = [];
        $budget = self::LOGGED_KEYS;

        foreach ($attributed as $key => $rows) {
            $teamId = $owners[$key]['team_id'];
            $report[$teamId] ??= ['keys' => 0, 'rows' => 0, 'named_keys' => []];
            $report[$teamId]['keys']++;
            $report[$teamId]['rows'] += $rows;

            if ($budget > 0) {
                $report[$teamId]['named_keys'][(string) $key] = $rows;
                $budget--;
            }
        }

        ksort($report);

        return $report;
    }

    /**
     * @param  list<string|int>  $keys
     */
    private function countNull(array $keys): int
    {
        $count = 0;

        foreach (array_chunk($keys, self::KEYS_PER_STATEMENT) as $chunk) {
            $count += DB::table('kpi_snapshots')
                ->whereNull('site_id')
                ->whereIn('site', array_map('strval', $chunk))
                ->count();
        }

        return $count;
    }
};
