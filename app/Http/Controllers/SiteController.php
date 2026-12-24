<?php

namespace App\Http\Controllers;

use App\Enums\InsightType;
use App\Http\Presenters\ContainerPresenter;
use App\Http\Requests\StoreSiteRequest;
use App\Http\Requests\UpdateSiteRequest;
use App\Http\Resources\SiteMilestoneResource;
use App\Http\Resources\SiteRecommendationResource;
use App\Models\Insight;
use App\Models\SearchEngineUpdate;
use App\Models\ServerContainer;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Services\DashboardOverviewService;
use App\Services\HealthScoreService;
use App\Services\MonitorReportService;
use App\Services\SearchClicksService;
use App\Services\SiteCockpitService;
use App\Services\SiteKpiHistoryService;
use App\Services\SiteRecommendationService;
use App\Services\SiteTrackingService;
use App\Services\Tascinx\TascinxAgentDispatcher;
use App\Services\TriageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class SiteController extends Controller
{
    /** Handled by SiteTrackingService, never mass-assigned from the request. */
    private const TRACKING_FIELDS = ['tracking_status', 'tracking_reason'];

    public function index(Request $request, DashboardOverviewService $overview, TriageService $triage): Response
    {
        $this->authorize('viewAny', Site::class);

        // Same sources as the dashboard (monitor states) and the inbox (open alerts), so the three pages agree.
        $team = $request->user()->team;
        $downMonitorIds = collect($team ? $overview->monitorStates($team) : [])
            ->where('status', 'down')
            ->keys();
        $openAlerts = $team ? $triage->openCountsBySite($team) : [];

        $sites = Site::withCount([
            'monitors',
            'monitors as monitors_down_count' => fn ($query) => $query->whereIn('monitors.id', $downMonitorIds),
        ])
            ->orderBy('alias')
            ->get()
            ->map(fn (Site $site) => [
                'id' => $site->id,
                'alias' => $site->alias,
                'organization' => $site->organization,
                'primary_domain' => $site->primary_domain,
                'type' => $site->type,
                'has_gsc' => $site->gsc_property !== null,
                'has_bing' => $site->bing_url !== null,
                'has_ga4' => $site->ga4_property !== null,
                'is_active' => $site->is_active,
                'tracking_status' => $site->tracking_status->value,
                'tracking_reason' => $site->tracking_reason,
                'tracking_changed_at' => $site->tracking_changed_at?->toIso8601String(),
                'monitors_count' => $site->monitors_count,
                'monitors_down' => $site->monitors_down_count,
                'alerts_critical' => $openAlerts[$site->id]['critical'] ?? 0,
                'alerts_warning' => $openAlerts[$site->id]['warning'] ?? 0,
            ]);

        return Inertia::render('Sites/Index', [
            'sites' => $sites->values(),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Site::class);

        return Inertia::render('Sites/Create', [
            'seoAlertDefaults' => $this->seoAlertDefaults(),
        ]);
    }

    public function store(StoreSiteRequest $request, SiteTrackingService $tracking): RedirectResponse
    {
        $this->authorize('create', Site::class);

        $validated = $request->validated();

        $site = Site::create(array_merge(
            Arr::except($validated, self::TRACKING_FIELDS),
            ['team_id' => $request->user()->team_id]
        ));
        $tracking->changeFromInput($site, $validated);

        return to_route('sites.index')->with('success', 'Site created successfully.');
    }

    public function show(
        Site $site,
        SiteCockpitService $cockpit,
        TriageService $triage,
        HealthScoreService $healthScore,
        SiteKpiHistoryService $kpiHistory,
        MonitorReportService $monitorReports,
        SiteRecommendationService $recommendations,
        SearchClicksService $searchClicks,
        Request $request,
    ): Response {
        $this->authorize('view', $site);

        // Eager-load relations needed by the cockpit builder.
        $site->load('server', 'team');

        // ── Site header ───────────────────────────────────────
        $server = $site->server;
        $siteProp = [
            'id' => $site->id,
            'name' => $site->alias,
            'domain' => $site->resolvedPrimaryDomain(),
            'locales' => $site->locales,
            'tracking_status' => $site->tracking_status->value,
            'tracking_reason' => $site->tracking_reason,
            'tracking_changed_at' => $site->tracking_changed_at?->toIso8601String(),
            'server' => $server
                ? ['id' => $server->id, 'name' => $server->name]
                : null,
            'is_up' => null, // computed below after cockpit()
            'health' => $this->computeSiteHealth($site, $healthScore),
        ];

        // ── Cockpit (cached 60s) ──────────────────────────────
        $cockpitData = $cockpit->cockpit($site);

        // Derive is_up from active monitors status (from the already-computed
        // monitors list — no extra query).
        $activeMonitors = collect($cockpitData['availability']['monitors'])
            ->where('status', '!=', 'paused');

        $siteProp['is_up'] = $activeMonitors->isEmpty()
            ? null
            : $activeMonitors->every(fn ($m) => $m['status'] === 'up');

        // Period of the KPI curves: only 30, 90 or 400 days, anything else is 90.
        $kpiDays = (int) $request->query('kpi_days');
        $kpiDays = in_array($kpiDays, [30, 90, 400], true) ? $kpiDays : 90;

        return Inertia::render('Sites/Show', [
            'site' => $siteProp,
            'cockpit' => $cockpitData,
            'insights' => $cockpit->insights($site, $triage),
            'openAlertCounts' => $cockpit->openAlertCounts($site, $triage),
            'timeline' => $cockpit->timeline($site),
            'containers' => $this->containers($site),
            // Closures: skipped on a partial reload that does not ask for them.
            // The *_28d series are rolling aggregates, not daily values.
            'kpiHistory' => fn () => $kpiHistory->history($site, $kpiDays, [
                'gsc.clicks_28d',
                'ga4.users_28d',
                'ga4.engagement_rate_28d',
                'adsense.earnings_28d',
                'amazon.earnings_*d',
            ]),
            'kpiDays' => fn () => $kpiDays,
            'searchUpdates' => fn () => SearchEngineUpdate::query()->where('engine', 'google')
                ->where('started_at', '<=', today()->endOfDay())
                ->where(fn ($query) => $query->whereNull('ended_at')
                    ->orWhere('ended_at', '>=', today()->subDays($kpiDays - 1)))
                ->orderBy('started_at')->get(['name', 'kind', 'started_at', 'ended_at', 'source_url']),
            // Google + Bing clicks added day by day over the same period as the KPI curves.
            'searchClicksDaily' => fn () => $searchClicks->dailySeries($site, $kpiDays),
            // Interventions of the site plus the team-wide markers, every status.
            'milestones' => fn () => SiteMilestoneResource::collection(
                SiteMilestone::query()->forSiteWithGlobal($site)
                    ->orderByDesc('occurred_on')
                    ->orderByDesc('id')
                    ->limit(500)
                    ->get()
            )->resolve(),
            // Weekly recommendations of the site, every status, best first.
            'recommendations' => fn () => SiteRecommendationResource::collection(
                $site->recommendations()->ranked()->limit(300)->get()->each->setRelation('site', $site)
            )->resolve(),
            'kanbanEnabled' => fn () => $recommendations->cardProvider($site->team_id) !== null,
            'kanbanProvider' => fn () => $recommendations->cardProvider($site->team_id),
            'agentEnabled' => fn () => app(TascinxAgentDispatcher::class)->isEnabledFor($site->team_id),
            'monitorReports' => fn () => $monitorReports->recentForSite($site, 10),
        ]);
    }

    /**
     * Docker services linked to this site, as ContainerPresenter rows plus the
     * server id needed to build each container's URL.
     *
     * @return array<int, array<string, mixed>>
     */
    private function containers(Site $site): array
    {
        $containers = $site->containers()->active()->with('site')->orderBy('name')->get();

        if ($containers->isEmpty()) {
            return [];
        }

        $alerts = Insight::withoutGlobalScopes()
            ->where('team_id', $site->team_id)
            ->whereIn('server_id', $containers->pluck('server_id')->unique())
            ->whereIn('payload->container_key', $containers->pluck('key'))
            ->ofType(InsightType::CONTAINER_HEALTH)
            ->unacknowledged()
            ->get()
            ->groupBy(fn (Insight $i): string => ($i->payload['server_id'] ?? '').'|'.($i->payload['container_key'] ?? ''));

        $minutes = config('monitoring.container_health.stale_minutes');
        $stale = $containers->pluck('server_id')->unique()->mapWithKeys(function (int $serverId) use ($minutes): array {
            $last = Cache::get("containers:last:{$serverId}");

            return [$serverId => $last === null || Carbon::parse($last)->lt(now()->subMinutes($minutes))];
        });

        return $containers->map(fn (ServerContainer $c): array => [
            ...ContainerPresenter::row($c, $alerts->get("{$c->server_id}|{$c->key}", collect()), $stale[$c->server_id], false),
            'server_id' => $c->server_id,
        ])->values()->all();
    }

    /**
     * Compute a {score, trend} health snapshot for a single site.
     *
     * Uses HealthScoreService::scoreForTeam() which is cached 5 minutes per
     * team — the team cache is shared with the dashboard, so this call is
     * almost always a cache hit on a warmed team. Kept outside cockpit:site:{id}
     * because the two caches have different TTLs (60s vs 300s).
     *
     * Returns null when no active monitors belong to the site.
     *
     * @return array{score: int, trend: string}|null
     */
    private function computeSiteHealth(Site $site, HealthScoreService $healthScore): ?array
    {
        $monitorIds = $site->monitors()->active()->pluck('id')->all();

        if (empty($monitorIds)) {
            return null;
        }

        $teamHealth = $healthScore->scoreForTeam($site->team);

        $siteEntries = array_filter(
            $teamHealth['sites'],
            fn (array $entry) => in_array($entry['monitor_id'], $monitorIds, true),
        );

        if (empty($siteEntries)) {
            return null;
        }

        $scores = array_column($siteEntries, 'score');
        $avgScore = (int) round(array_sum($scores) / count($scores));

        // Trend: prefer 'up' if any entry is improving, else 'down' if any is
        // degrading, else 'flat'. This surfaces the most actionable signal.
        $trends = array_column($siteEntries, 'trend');
        $trend = in_array('up', $trends, true)
            ? 'up'
            : (in_array('down', $trends, true) ? 'down' : 'flat');

        return ['score' => $avgScore, 'trend' => $trend];
    }

    public function edit(Site $site): Response
    {
        $this->authorize('update', $site);

        return Inertia::render('Sites/Edit', [
            'site' => $site,
            'seoAlertDefaults' => $this->seoAlertDefaults(),
        ]);
    }

    public function update(UpdateSiteRequest $request, Site $site, SiteTrackingService $tracking): RedirectResponse
    {
        $this->authorize('update', $site);

        $validated = $request->validated();

        $site->update(Arr::except($validated, self::TRACKING_FIELDS));
        $tracking->changeFromInput($site, $validated);

        return to_route('sites.index')->with('success', 'Site updated successfully.');
    }

    /**
     * Global SEO alert volume floors, shown as placeholders for the per-site overrides.
     *
     * @return array{min_impressions: int, min_users: int}
     */
    private function seoAlertDefaults(): array
    {
        return [
            'min_impressions' => (int) config('monitoring.seo_alert_min_impressions', 100),
            'min_users' => (int) config('monitoring.seo_alert_min_users', 200),
        ];
    }

    public function destroy(Site $site): RedirectResponse
    {
        $this->authorize('delete', $site);

        $site->delete();

        return to_route('sites.index')->with('success', 'Site deleted successfully.');
    }
}
