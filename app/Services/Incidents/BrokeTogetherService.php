<?php

namespace App\Services\Incidents;

use App\Enums\ContainerEventType;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Server;
use App\Models\Team;
use App\Support\SiteScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What else happened around the outages in progress: sites, containers, deploys
 * and servers on one time axis, with the facts OutageLinker lets through.
 *
 * Nothing is read when nothing is down. Otherwise the number of queries is fixed
 * and each one is bounded in time (24 hours at most) and in rows.
 */
class BrokeTogetherService
{
    /** The axis covers the latest outage and the hour before it, in the first of these that fits. */
    private const WINDOWS = [6, 12, 24];

    private const MAX_ROWS = ['sites' => 4, 'containers' => 4, 'deploys' => 3, 'servers' => 3];

    /** Events of one container closer than this are drawn as one mark. */
    private const MARK_MINUTES = 10;

    /** The server agent reports every 5 minutes: past this, it has stopped. Same delay as the servers page. */
    private const SILENT_AFTER_MINUTES = 15;

    /** A site often comes back restarted right after a failure: the restart then says nothing more. */
    private const RESTART_AFTER_FAILURE_MINUTES = 5;

    private const FAILURES = [ContainerEventType::OOM, ContainerEventType::CRASH, ContainerEventType::UNHEALTHY, ContainerEventType::ROLLBACK];

    /**
     * The site a container belongs to. Its own link first; otherwise the site of its
     * Compose application, when the application serves only one site.
     */
    private const CONTAINER_SITE = <<<'SQL'
        COALESCE(c.site_id, (
            SELECT MIN(o.site_id) FROM server_containers o
            WHERE c.kind = 'compose' AND o.kind = 'compose' AND o.server_id = c.server_id AND o.project = c.project AND o.site_id IS NOT NULL
            HAVING COUNT(DISTINCT o.site_id) = 1
        ))
        SQL;

    public function __construct(private readonly OutageLinker $linker) {}

    /** @return array<string, mixed>|null null when nothing is down in this scope */
    public function board(Team $team, ?SiteScope $scope = null): ?array
    {
        $now = now();
        $all = $this->outages($team);
        $visible = $this->inScope($all, $scope);

        if ($visible->isEmpty()) {
            return null;
        }

        $hours = $this->windowHours($visible->max('started_at'), $now);
        $from = $now->copy()->subHours($hours);
        $scoped = $visible->count() !== $all->count() || ($scope !== null && $scope->mode !== SiteScope::MODE_ALL);

        // Only an outage that started on the axis can be compared with what is drawn on it.
        $recent = $all->filter(fn (array $o): bool => $o['started_at']->gte($from))->values();
        $downSites = $all->pluck('site_id')->filter()->unique()->values();

        $servers = $this->servers($team, $from, $now);
        $visibleIds = $visible->pluck('id');
        $facts = collect($this->linker->facts($recent->all(), $this->leads($recent), $servers))
            ->filter(fn (array $fact): bool => $visibleIds->intersect($fact['outages'])->isNotEmpty())
            ->values();

        $examined = $recent->whereIn('id', $visibleIds)->values();
        $unlinked = $examined->whereNotIn('id', $facts->pluck('outages')->flatten())->values();
        $visibleSites = $visible->pluck('site_id')->filter()->unique();

        $containers = $this->containerRows($team, $visibleSites, $from);
        $lanes = [
            'sites' => $this->outageRows($visible, $from),
            'containers' => $containers->where('lane', 'containers'),
            'deploys' => $this->deployRows($team, $visibleSites, $from, $containers->where('lane', 'deploys')),
            'servers' => $this->serverRows($servers, $all, $visible, $facts, $from),
        ];

        return [
            'from' => $from->toIso8601String(),
            'to' => $now->toIso8601String(),
            'hours' => $hours,
            'facts' => $facts->take(OutageLinker::MAX_FACTS)->pluck('text')->all() ?: [$this->nothingKnown($examined, $hours)],
            'linked' => $facts->isNotEmpty(),
            'note' => $facts->isNotEmpty() && $unlinked->isNotEmpty() ? $this->remainder($unlinked) : null,
            'lanes' => collect($lanes)->map(function (Collection $rows, string $key) use ($scoped): array {
                // Focused on one site, what has no link with it is noise.
                $rows = $scoped ? $rows->filter(fn (array $r): bool => $r['linked'] || ($r['hosts'] ?? false)) : $rows;
                [$near, $loose] = $rows->sortBy([['last', 'desc']])->values()->partition(fn (array $r): bool => $r['linked'] || ($r['hosts'] ?? false));
                $max = self::MAX_ROWS[$key];
                $clean = fn (Collection $rows): array => $rows->take($max)->map(fn (array $r): array => collect($r)->except(['last', 'lane', 'hosts'])->all())->values()->all();

                return [
                    'key' => $key,
                    'rows' => $clean($near),
                    'more' => max(0, $near->count() - $max),
                    // The same period, without a known link: the page only shows it on demand.
                    'loose' => $clean($loose),
                    'loose_more' => max(0, $loose->count() - $max),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Outages in progress on the active monitors of the team, one per monitor, oldest first.
     *
     * @return Collection<int, array{id: int, monitor_id: int, name: string, cause: string, started_at: Carbon, site_id: ?int, server_id: ?int}>
     */
    private function outages(Team $team): Collection
    {
        return MonitorIncident::withoutGlobalScopes()
            ->availability()
            ->active()
            ->join('monitors', 'monitors.id', '=', 'monitor_incidents.monitor_id')
            ->leftJoin('sites', fn ($join) => $join->on('sites.id', '=', 'monitors.site_id')->on('sites.team_id', '=', 'monitors.team_id'))
            ->where('monitors.team_id', $team->id)
            ->where('monitors.is_active', true)
            ->orderBy('monitor_incidents.started_at')
            ->get(['monitor_incidents.id', 'monitor_incidents.monitor_id', 'monitor_incidents.cause', 'monitor_incidents.started_at',
                'monitors.name', 'sites.id as site_id', 'sites.server_id'])
            ->unique('monitor_id')
            ->map(fn (MonitorIncident $i): array => [
                'id' => $i->id,
                'monitor_id' => $i->monitor_id,
                'name' => $i->name,
                'cause' => $i->cause->label(),
                'started_at' => $i->started_at,
                'site_id' => $i->site_id === null ? null : (int) $i->site_id,
                'server_id' => $i->server_id === null ? null : (int) $i->server_id,
            ])
            ->values()
            ->toBase();
    }

    private function inScope(Collection $outages, ?SiteScope $scope): Collection
    {
        return match (true) {
            $scope !== null && $scope->isSite() && $scope->site !== null => $outages->where('site_id', $scope->site->id)->values(),
            $scope !== null && $scope->isUnassigned() => $outages->whereNull('site_id')->values(),
            default => $outages,
        };
    }

    private function windowHours(Carbon $latest, Carbon $now): int
    {
        foreach (self::WINDOWS as $hours) {
            if ($latest->gte($now->copy()->subHours($hours)->addMinutes(OutageLinker::LEAD_MINUTES))) {
                return $hours;
            }
        }

        return self::WINDOWS[array_key_last(self::WINDOWS)];
    }

    /**
     * For each outage, the last event of each kind on the containers and the
     * deployed application of its own site, in the hour before it.
     *
     * @return array<int, list<array{at: Carbon, text: string}>>
     */
    private function leads(Collection $outages): array
    {
        $ids = $outages->whereNotNull('site_id')->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $base = fn (): Builder => DB::table('monitor_incidents as i')
            ->join('monitors as m', 'm.id', '=', 'i.monitor_id')
            ->whereIn('i.id', $ids);
        $before = 'BETWEEN i.started_at - INTERVAL \''.OutageLinker::LEAD_MINUTES.' minutes\' AND i.started_at';

        $events = $base()
            ->join('servers as s', 's.team_id', '=', 'm.team_id')
            ->join('server_containers as c', fn ($join) => $join->on('c.server_id', '=', 's.id')->whereRaw(self::CONTAINER_SITE.' = m.site_id'))
            ->join('container_events as e', 'e.server_container_id', '=', 'c.id')
            ->whereRaw("e.occurred_at {$before}")
            ->where('e.type', '!=', ContainerEventType::RECOVERED->value)
            ->groupBy('i.id', 'c.id', 'c.name', 'e.type')
            ->selectRaw('i.id, c.id as container_id, c.name, e.type, MAX(e.occurred_at) as at')
            ->get();

        $deploys = $base()
            ->join('sites as s', fn ($join) => $join->on('s.id', '=', 'm.site_id')->where('s.dokploy_app_id', '!=', ''))
            ->join('deploy_events as d', fn ($join) => $join->on('d.application_id', '=', 's.dokploy_app_id')->on('d.team_id', '=', 'm.team_id'))
            ->whereRaw("d.deployed_at {$before}")
            ->groupBy('i.id', 'd.application_name')
            ->selectRaw('i.id, d.application_name as name, MAX(d.deployed_at) as at')
            ->get();

        $leads = [];
        foreach ($events->groupBy(['id', 'container_id'])->flatten(1) as $kinds) {
            $failedAt = $kinds->whereIn('type', [ContainerEventType::OOM->value, ContainerEventType::CRASH->value])->max('at');
            foreach ($kinds as $event) {
                $type = ContainerEventType::from($event->type);
                $at = Carbon::parse($event->at);
                if ($type === ContainerEventType::RESTART && $failedAt !== null
                    && Carbon::parse($failedAt)->diffInMinutes($at) <= self::RESTART_AFTER_FAILURE_MINUTES) {
                    continue;
                }
                $leads[$event->id][] = ['at' => $at, 'text' => "its container {$event->name} ".$this->verb($type)];
            }
        }
        foreach ($deploys as $deploy) {
            $leads[$deploy->id][] = ['at' => Carbon::parse($deploy->at), 'text' => "a deploy of {$deploy->name}"];
        }

        return $leads;
    }

    /**
     * One row per container with a failure on the axis, one per service or Compose application deployed.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function containerRows(Team $team, Collection $downSites, Carbon $from): Collection
    {
        $types = [...self::FAILURES, ContainerEventType::DEPLOY];
        $marks = DB::table('container_events as e')
            ->whereIn('e.server_container_id', fn ($q) => $q->select('c.id')->from('server_containers as c')
                ->join('servers as s', 's.id', '=', 'c.server_id')->where('s.team_id', $team->id))
            ->where('e.occurred_at', '>=', $from)
            ->where('e.occurred_at', '<=', now())
            ->whereIn('e.type', $types)
            ->groupByRaw("e.server_container_id, e.type, date_bin('".self::MARK_MINUTES." minutes', e.occurred_at, TIMESTAMP '2000-01-01')")
            ->selectRaw('e.server_container_id as id, e.type, MAX(e.occurred_at) as at, COUNT(*) as count')
            ->orderByDesc('at')
            ->limit(1000)
            ->get();

        if ($marks->isEmpty()) {
            return collect();
        }

        $containers = DB::table('server_containers as c')->join('servers as s', 's.id', '=', 'c.server_id')
            ->whereIn('c.id', $marks->pluck('id')->unique())
            ->selectRaw('c.id, c.name, c.kind, c.project, c.server_id, s.name as server, '.self::CONTAINER_SITE.' as site_id')->get()->keyBy('id');

        return $marks
            ->groupBy(function (object $m) use ($containers): string {
                $c = $containers[$m->id];

                return match (true) {
                    $m->type !== ContainerEventType::DEPLOY->value => "containers:{$m->id}",
                    $c->kind === 'compose' && $c->project !== null => "deploys:{$c->server_id}:{$c->project}",
                    default => "deploys:{$m->id}",
                };
            })
            ->pipe(fn (Collection $rows): Collection => $this->tellApart($rows->map(function (Collection $marks, string $key) use ($containers, $downSites): array {
                $container = $containers[$marks->first()->id];
                $lane = explode(':', $key)[0];
                $stack = $lane === 'deploys' && $container->kind === 'compose' ? $container->project : null;
                // An application deployed at once is one mark, however many containers it has.
                $drawn = $stack === null ? $marks : $marks->unique(fn (object $m): string => substr($m->at, 0, 16));

                return [
                    'lane' => $lane,
                    'key' => $key,
                    'label' => $stack ?? $container->name,
                    'detail' => $lane === 'deploys' ? null : $marks->groupBy('type')
                        ->map(fn (Collection $kind, string $type): string => $this->noun(ContainerEventType::from($type), (int) $kind->sum('count')))
                        ->join(', '),
                    'href' => $stack === null ? route('servers.containers.show', [$container->server_id, $container->id]) : route('servers.containers', $container->server_id),
                    'server' => $container->server,
                    'site_id' => $container->site_id,
                    'linked' => $container->site_id !== null && $downSites->contains($container->site_id),
                    'spans' => [],
                    'marks' => $drawn->sortBy('at')->map(fn (object $m): array => $this->mark($m->at, $this->noun(ContainerEventType::from($m->type), (int) $m->count)))->values()->all(),
                    'last' => $marks->max('at'),
                ];
            })->values()));
    }

    /** The same name on two servers reads as a duplicate: those rows, and only those, name their server. */
    private function tellApart(Collection $rows): Collection
    {
        $servers = $rows->groupBy('label')->map(fn (Collection $same): int => $same->pluck('server')->unique()->count());

        return $rows->map(function (array $row) use ($servers): array {
            if ($servers[$row['label']] > 1) {
                $row['label'] .= " ({$row['server']})";
            }
            unset($row['server']);

            return $row;
        });
    }

    /** Deploys announced by Dokploy, then those only seen on the containers. */
    private function deployRows(Team $team, Collection $downSites, Carbon $from, Collection $seenOnContainers): Collection
    {
        $announced = DB::table('deploy_events as d')
            ->where('d.team_id', $team->id)
            ->whereBetween('d.deployed_at', [$from, now()])
            ->orderByDesc('d.deployed_at')
            ->limit(200)
            ->get(['d.application_id', 'd.application_name', 'd.deployed_at', 'd.smoke_test_status']);

        $sites = $announced->isEmpty() ? collect() : DB::table('sites')->where('team_id', $team->id)
            ->whereIn('dokploy_app_id', $announced->pluck('application_id')->unique())
            ->get(['id', 'dokploy_app_id'])->groupBy('dokploy_app_id');

        $rows = $announced->groupBy('application_id')->map(function (Collection $deploys, string $app) use ($sites, $downSites): array {
            $served = ($sites[$app] ?? collect())->pluck('id');

            return [
                'key' => 'deploys:app:'.$app,
                'label' => $deploys->first()->application_name,
                'detail' => $deploys->contains('smoke_test_status', 'failed') ? 'failed its smoke tests' : null,
                'href' => route('deployments.index'),
                'sites' => $served->all(),
                'linked' => $served->intersect($downSites)->isNotEmpty(),
                'spans' => [],
                'marks' => $deploys->sortBy('deployed_at')->map(fn (object $d): array => $this->mark($d->deployed_at, 'Deployed'))->values()->all(),
                'last' => $deploys->max('deployed_at'),
            ];
        })->values();

        // The same deploy seen from both sides is one deploy.
        $covered = $rows->pluck('sites')->flatten();

        return $rows->concat($seenOnContainers->reject(fn (array $r): bool => $r['site_id'] !== null && $covered->contains($r['site_id'])))
            ->map(fn (array $r): array => collect($r)->except(['sites', 'site_id'])->all())
            ->values();
    }

    private function outageRows(Collection $outages, Carbon $from): Collection
    {
        return $outages->map(fn (array $o): array => [
            'key' => 'sites:'.$o['id'],
            'label' => $o['name'],
            'detail' => $o['cause'],
            'href' => route('monitors.show', $o['monitor_id']),
            'linked' => true,
            'spans' => [$this->barFrom($o['started_at'], null, $from)],
            'marks' => [],
            'last' => $o['started_at'],
        ]);
    }

    /**
     * Active servers of the team, the number of sites monitored on each, and the
     * periods they spent over a critical threshold or without reporting.
     *
     * @return array<int, array{name: string, sites: int, breaches: list<array{at: ?Carbon, until: ?Carbon, text: string, detail: string}>}>
     */
    private function servers(Team $team, Carbon $from, Carbon $now): array
    {
        $servers = Server::withoutGlobalScopes()->where('team_id', $team->id)->where('is_active', true)->get(['id', 'name', 'settings']);
        if ($servers->isEmpty()) {
            return [];
        }

        $monitored = Monitor::withoutGlobalScopes()
            ->join('sites', 'sites.id', '=', 'monitors.site_id')
            ->where('monitors.team_id', $team->id)
            ->where('monitors.is_active', true)
            ->whereIn('sites.server_id', $servers->pluck('id'))
            ->groupBy('sites.server_id')
            ->selectRaw('sites.server_id, COUNT(DISTINCT sites.id) as sites')
            ->pluck('sites', 'server_id');

        $runs = $this->breaches($servers, $from->copy()->subMinutes(OutageLinker::LEAD_MINUTES), $now);

        return $servers->mapWithKeys(fn (Server $s): array => [$s->id => [
            'name' => $s->name,
            'sites' => (int) ($monitored[$s->id] ?? 0),
            'breaches' => $runs[$s->id] ?? [],
        ]])->all();
    }

    /**
     * Consecutive samples over the critical threshold, grouped into periods by the database.
     *
     * @param  Collection<int, Server>  $servers
     * @return array<int, list<array{at: ?Carbon, until: ?Carbon, text: string, detail: string}>>
     */
    private function breaches(Collection $servers, Carbon $since, Carbon $now): array
    {
        $names = $servers->pluck('name', 'id');
        $limits = [];
        foreach ($servers as $server) {
            $t = $server->thresholds();
            $cores = (int) ($t['load_cores'] ?? $t['load_cores_default'] ?? 0);
            array_push($limits, [$server->id, 'disk', $t['disk_critical'], 1], [$server->id, 'ram', $t['ram_critical'], 1],
                [$server->id, 'cpu', $t['cpu_critical'], (int) $t['cpu_sustained_points']]);
            if ($cores > 0) {
                $limits[] = [$server->id, 'load', $t['load_critical'] * $cores, 1];
            }
        }

        $values = implode(',', array_fill(0, count($limits), '(?::bigint, ?::text, ?::numeric, ?::int)'));
        $runs = DB::select(<<<SQL
            WITH limits (server_id, metric, ceiling, points) AS (VALUES {$values}),
            samples AS (
                SELECT m.server_id, l.metric, l.ceiling, l.points, m.captured_at,
                    COALESCE(CASE l.metric WHEN 'disk' THEN m.disk_percent WHEN 'ram' THEN m.ram_percent WHEN 'cpu' THEN m.cpu_percent ELSE m.load_avg_5 END >= l.ceiling, false) AS high
                FROM server_metrics m JOIN limits l ON l.server_id = m.server_id
                WHERE m.captured_at BETWEEN ? AND ?
            ),
            runs AS (
                SELECT *, COUNT(*) FILTER (WHERE NOT high) OVER (PARTITION BY server_id, metric ORDER BY captured_at) AS run,
                    MAX(captured_at) OVER (PARTITION BY server_id, metric) AS latest
                FROM samples
            )
            SELECT server_id, metric, ceiling, run, MIN(captured_at) AS started, MAX(captured_at) AS ended, MAX(captured_at) = MAX(latest) AS ongoing
            FROM runs WHERE high GROUP BY server_id, metric, ceiling, points, run HAVING COUNT(*) >= points
            ORDER BY started DESC LIMIT 200
            SQL, [...array_merge(...$limits), $since, $now]);

        $periods = [];
        foreach ($runs as $r) {
            $limit = rtrim(rtrim(number_format((float) $r->ceiling, 1, '.', ''), '0'), '.').($r->metric === 'load' ? '' : '%');
            $what = ['disk' => 'disk use', 'ram' => 'memory use', 'cpu' => 'CPU use', 'load' => 'load'][$r->metric];
            $periods[$r->server_id][] = [
                // Already over in the first sample read: when it started is not known.
                'at' => (int) $r->run === 0 ? null : Carbon::parse($r->started),
                'until' => $r->ongoing ? null : Carbon::parse($r->ended),
                'text' => "{$what} on {$names[$r->server_id]} was first measured above {$limit}",
                'detail' => "{$what} above {$limit}",
            ];
        }

        $last = DB::table('server_metrics')->whereIn('server_id', $servers->pluck('id'))->whereBetween('captured_at', [$since, $now])
            ->groupBy('server_id')->selectRaw('server_id, MAX(captured_at) as at')->pluck('at', 'server_id');
        foreach ($last as $serverId => $at) {
            $at = Carbon::parse($at);
            if ($at->lt($now->copy()->subMinutes(self::SILENT_AFTER_MINUTES))) {
                $periods[$serverId][] = ['at' => $at, 'until' => null, 'text' => "the last report from {$names[$serverId]}", 'detail' => 'no report'];
            }
        }

        return $periods;
    }

    private function serverRows(array $servers, Collection $all, Collection $visible, Collection $facts, Carbon $from): Collection
    {
        $rows = collect();
        foreach ($servers as $id => $server) {
            $down = $all->where('server_id', $id)->pluck('site_id')->unique()->count();
            $hosts = $visible->contains('server_id', $id);

            foreach (collect($server['breaches'])->groupBy('detail') as $detail => $periods) {
                $periods = $periods->filter(fn (array $p): bool => $p['until'] === null || $p['until']->gte($from));
                if ($periods->isEmpty()) {
                    continue;
                }
                $rows->push([
                    'key' => "servers:{$id}:{$detail}",
                    'label' => $server['name'],
                    // How much of the server is down tells how much to read into it.
                    'detail' => match (true) {
                        ! $hosts || $server['sites'] <= 1 => $detail,
                        $down >= $server['sites'] => "{$detail}, outage on all of its {$server['sites']} sites",
                        default => "{$detail}, outage on {$down} of its {$server['sites']} sites",
                    },
                    'href' => route('servers.show', $id),
                    'hosts' => $hosts,
                    'linked' => $hosts && ($facts->contains('server_id', $id) || $server['sites'] === 1),
                    'spans' => $periods->map(fn (array $p): array => $this->barFrom($p['at'], $p['until'], $from))->values()->all(),
                    'marks' => [],
                    'last' => $periods->max(fn (array $p) => $p['at'] ?? $from),
                ]);
            }
        }

        return $rows;
    }

    private function nothingKnown(Collection $examined, int $hours): string
    {
        return match (true) {
            $examined->isEmpty() => "None of these outages started in the last {$hours} hours.",
            $examined->count() > 1 => "No related event on record in the hour before any of these {$examined->count()} outages.",
            $examined->first()['site_id'] === null => "{$examined->first()['name']} belongs to no site, so nothing on record can be linked to it.",
            default => "No related event on record in the hour before {$examined->first()['name']} went down.",
        };
    }

    private function remainder(Collection $unlinked): string
    {
        return $unlinked->count() === 1
            ? "No related event on record before {$unlinked->first()['name']} went down."
            : "No related event on record before the {$unlinked->count()} other outages.";
    }

    /** @return array{from: ?string, to: ?string} null means beyond the edge of the axis, or still going on */
    private function barFrom(?Carbon $start, ?Carbon $end, Carbon $from): array
    {
        return [
            'from' => $start === null || $start->lt($from) ? null : $start->toIso8601String(),
            'to' => $end?->toIso8601String(),
        ];
    }

    /** @return array{at: string, label: string} */
    private function mark(string $at, string $label): array
    {
        return ['at' => Carbon::parse($at)->toIso8601String(), 'label' => $label];
    }

    private function verb(ContainerEventType $type): string
    {
        return match ($type) {
            ContainerEventType::OOM => 'was killed for lack of memory',
            ContainerEventType::CRASH => 'crashed',
            ContainerEventType::UNHEALTHY => 'became unhealthy',
            ContainerEventType::RESTART => 'restarted',
            ContainerEventType::DEPLOY => 'was redeployed',
            ContainerEventType::ROLLBACK => 'was rolled back',
            ContainerEventType::RECOVERED => 'recovered',
        };
    }

    private function noun(ContainerEventType $type, int $count): string
    {
        $noun = match ($type) {
            ContainerEventType::OOM => 'out of memory',
            ContainerEventType::CRASH => 'crashed',
            ContainerEventType::UNHEALTHY => 'unhealthy',
            ContainerEventType::ROLLBACK => 'rolled back',
            ContainerEventType::DEPLOY => 'deployed',
            default => $type->value,
        };

        return $count > 1 ? "{$noun} {$count} times" : $noun;
    }
}
