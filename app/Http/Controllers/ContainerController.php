<?php

namespace App\Http\Controllers;

use App\Enums\ContainerEventType;
use App\Enums\InsightType;
use App\Http\Presenters\ContainerPresenter;
use App\Http\Presenters\InsightTriagePresenter;
use App\Models\ContainerEvent;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Site;
use App\Services\Containers\ContainerHealthDetector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContainerController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Server::class);
        $servers = Server::where('team_id', $request->user()->team_id)->orderBy('name')->get();
        $server = $request->has('server')
            ? $servers->firstWhere('id', $request->query('server'))
            : null;
        if (! $request->has('server')) {
            // One query for all servers, rather than testing each relation separately.
            $ids = ServerContainer::active()->whereIn('server_id', $servers->modelKeys())->distinct()->pluck('server_id');
            $server = $servers->first(fn (Server $s) => $ids->contains($s->id)) ?? $servers->first();
        } else {
            abort_if($server === null, 404);
        }
        if ($server === null) {
            return Inertia::render('Containers/Index', [
                'servers' => [], 'server' => null, 'summary' => null, 'host' => null, 'containers' => [], 'events' => [],
            ]);
        }
        $this->authorize('view', $server);

        return Inertia::render('Containers/Index', [
            'servers' => $servers->map(fn (Server $s) => $s->only('id', 'name'))->values(),
            'server' => $server->only('id', 'name'),
            ...$this->inventory($server),
            'events' => $this->events($server->containers()->pluck('id'), 7, 50),
        ]);
    }

    public function server(Request $request, Server $server): Response
    {
        $this->authorize('view', $server);

        return Inertia::render('Servers/Containers', [
            'server' => $server->only('id', 'name'),
            'view' => $request->query('view') === 'mosaic' ? 'mosaic' : 'dock',
            ...$this->inventory($server),
        ]);
    }

    public function show(Request $request, Server $server, ServerContainer $container, ContainerHealthDetector $detector): Response
    {
        $this->authorize('view', $server);
        abort_unless($container->server_id === $server->id, 404);
        $container->load('site');
        $period = $request->query('period', '7d');
        $period = in_array($period, ['24h', '7d', '30d'], true) ? $period : '7d';
        [$since, $bucket] = match ($period) {
            '24h' => [now()->subDay(), null],
            '30d' => [now()->subDays(30), '6 hours'],
            default => [now()->subDays(7), '1 hour'],
        };
        $base = $container->metrics()->whereBetween('captured_at', [$since, now()]);
        $history = $bucket === null
            ? $base->orderBy('captured_at')->get()->map(fn ($m) => [
                't' => $m->captured_at->toIso8601String(), 'mem' => (float) $m->mem_used_mb,
                'cpu' => (float) $m->cpu_percent, 'limit' => $m->mem_limit_mb !== null ? (float) $m->mem_limit_mb : null,
            ])
            : $base->selectRaw("date_bin(?::interval, captured_at, TIMESTAMP '2000-01-01') as bucket,
                AVG(mem_used_mb) as mem, AVG(cpu_percent) as cpu, AVG(mem_limit_mb) as mem_limit", [$bucket])
                ->groupBy('bucket')->orderBy('bucket')->get()->map(fn ($m) => [
                    't' => Carbon::parse($m->bucket)->toIso8601String(), 'mem' => (float) $m->mem,
                    'cpu' => (float) $m->cpu, 'limit' => $m->mem_limit !== null ? (float) $m->mem_limit : null,
                ]);
        $insights = $this->insights($server)->where('payload->container_key', $container->key)
            ->with(['linkedSite', 'server', 'monitor'])->get();
        $deployed = $container->events()->where('type', ContainerEventType::DEPLOY)
            ->where('occurred_at', '>', now()->subHours(3))->where('occurred_at', '<=', now())->exists();

        return Inertia::render('Containers/Show', [
            'server' => $server->only('id', 'name'),
            'sites' => $this->selectableSites($server, $container),
            'container' => [...ContainerPresenter::row($container, $insights, $this->snapshot($server)['stale'], $deployed),
                ...$container->only('exit_code', 'restart_count', 'image_size_mb', 'update_state', 'container_id')],
            'period' => $period, 'history' => $history->values(),
            'events' => $this->events(collect([$container->id]), 30),
            'rules' => $detector->ruleStates($container),
            'insights' => $insights->map(fn (Insight $i) => InsightTriagePresenter::present($i))->values(),
        ]);
    }

    public function linkSite(Request $request, Server $server, ServerContainer $container): RedirectResponse
    {
        $this->authorize('update', $server);
        abort_unless($container->server_id === $server->id, 404);

        $data = $request->validate([
            'site_id' => [
                'nullable', 'integer',
                Rule::exists('sites', 'id')->where('team_id', $server->team_id),
            ],
        ]);

        // A chosen site is a manual link the automatic linker never overwrites;
        // clearing it hands the container back to the automatic linker.
        $container->update([
            'site_id' => $data['site_id'] ?? null,
            'site_link_manual' => ($data['site_id'] ?? null) !== null,
        ]);

        return back();
    }

    /**
     * Sites hosted on the server, plus the container's linked site when a manual
     * link points to a site that has since moved to another server.
     *
     * @return Collection<int, array{id: int, name: string|null, domain: string|null}>
     */
    private function selectableSites(Server $server, ServerContainer $container): Collection
    {
        $sites = Site::withoutGlobalScopes()->where('team_id', $server->team_id)
            ->where('server_id', $server->id)->orderBy('alias')->get();

        if ($container->site !== null && ! $sites->contains('id', $container->site->id)) {
            $sites->push($container->site);
        }

        return $sites->map(fn (Site $s) => ['id' => $s->id, 'name' => $s->alias, 'domain' => $s->resolvedPrimaryDomain()])->values();
    }

    private function insights(Server $server): Builder
    {
        return Insight::withoutGlobalScopes()->where('team_id', $server->team_id)
            ->where('server_id', $server->id)->ofType(InsightType::CONTAINER_HEALTH)->unacknowledged();
    }

    private function snapshot(Server $server): array
    {
        $last = Cache::get("containers:last:{$server->id}");
        $captured = $last !== null ? Carbon::parse($last) : null;

        return ['captured_at' => $captured?->toIso8601String(),
            'stale' => $captured === null || $captured->lt(now()->subMinutes(config('monitoring.container_health.stale_minutes')))];
    }

    private function inventory(Server $server): array
    {
        $containers = $server->containers()->active()->with('site')->orderBy('name')->get();
        $insights = $this->insights($server)->whereIn('payload->container_key', $containers->pluck('key'))->get()->groupBy('payload.container_key');
        $deploys = ContainerEvent::whereIn('server_container_id', $containers->modelKeys())
            ->where('type', ContainerEventType::DEPLOY)->where('occurred_at', '>', now()->subHours(3))
            ->where('occurred_at', '<=', now())->selectRaw('server_container_id, MAX(occurred_at) as deployed_at')
            ->groupBy('server_container_id')->pluck('deployed_at', 'server_container_id');
        $snapshot = $this->snapshot($server);
        $rows = $containers->map(fn (ServerContainer $c) => ContainerPresenter::row(
            $c, $insights->get($c->key, collect()), $snapshot['stale'], $deploys->has($c->id),
        ))->values();

        return ['containers' => $rows,
            'summary' => ContainerPresenter::summary($rows, $snapshot['captured_at'], $snapshot['stale']),
            'host' => ContainerPresenter::host($rows, Cache::get("containers:host:{$server->id}", []), $server->latestMetric())];
    }

    private function events(Collection $ids, int $days, ?int $limit = null): Collection
    {
        return ContainerEvent::whereIn('server_container_id', $ids)->with('serverContainer')
            ->whereBetween('occurred_at', [now()->subDays($days), now()])->latest('occurred_at')->orderByDesc('id')
            ->when($limit !== null, fn ($q) => $q->limit($limit))->get()
            ->map(fn (ContainerEvent $e) => ContainerPresenter::event($e))->values();
    }
}
