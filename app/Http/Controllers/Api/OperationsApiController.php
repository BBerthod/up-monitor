<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Presenters\InsightApiPresenter;
use App\Models\DeployEvent;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\MonitorLighthouseScore;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\WarmRun;
use App\Models\WarmSite;
use App\Support\LighthouseAuditability;
use App\Support\SecretRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Read-only operational API (Bearer / Sanctum).
 *
 * Exposes everything the web UI shows about the health of the fleet so an
 * external agent can build a daily report: incidents, insights, servers,
 * cache warming, deployments, heartbeats and Lighthouse. Every endpoint is a
 * GET and never mutates state. Team scoping comes from the models' global
 * scopes, as on the other API controllers.
 *
 * GET /api/overview aggregates all of it in one call and derives a flat,
 * severity-sorted "attention" list.
 */
class OperationsApiController extends Controller
{
    /** Minutes without a server metric before a reporting server is "silent". */
    private const SERVER_SILENT_MINUTES = 15;

    public function overview(): JsonResponse
    {
        $incidents = $this->incidentsData(24, 'all', 50);
        $insights = $this->insightsData('open', null, null, 30);
        $servers = $this->serversData();
        $warming = $this->warmSitesData();
        $deployments = $this->deploymentsData(72, null, 50);
        $heartbeats = $this->heartbeatsData();
        $lighthouse = $this->lighthouseData(60, 20);
        $monitors = $this->monitorsData();
        $queues = $this->queuesData();

        $attention = $this->buildAttention($monitors, $incidents, $insights, $servers, $warming, $deployments, $heartbeats, $lighthouse, $queues);

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'verdict' => $this->verdict($attention),
            'attention' => $attention,
            'monitors' => $monitors,
            'incidents' => $incidents,
            'insights' => $insights,
            'servers' => $servers,
            'warming' => $warming,
            'deployments' => $deployments,
            'heartbeats' => $heartbeats,
            'lighthouse' => $lighthouse,
            'queues' => $queues,
        ]);
    }

    public function incidents(Request $request): JsonResponse
    {
        $status = in_array($request->input('status'), ['open', 'resolved', 'all'], true)
            ? $request->input('status')
            : 'all';

        return response()->json($this->incidentsData(
            $this->bounded($request->integer('hours', 24), 1, 2160),
            $status,
            $this->bounded($request->integer('limit', 100), 1, 500),
        ));
    }

    /**
     * Which jobs failed. The payload and the stack trace are never returned:
     * both can carry user data. The table is shared by all teams, so the exception
     * text is only returned to a super admin.
     */
    public function failedJobs(Request $request): JsonResponse
    {
        $hours = $this->bounded($request->integer('hours', 24), 1, 2160);
        $showException = $request->user()->isSuperAdmin();

        $rows = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subHours($hours))
            ->orderByDesc('failed_at')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (object $job): array => [
                'id' => $job->id,
                'uuid' => $job->uuid,
                'queue' => $job->queue,
                'job' => json_decode($job->payload, true)['displayName'] ?? null,
                'failed_at' => now()->parse($job->failed_at)->toIso8601String(),
                'exception' => $showException
                    ? mb_substr(SecretRedactor::redact(rtrim(Str::before($job->exception, "\n"), "\r")), 0, 300)
                    : null,
            ])
            ->values()
            ->all();

        return response()->json([
            'window_hours' => $hours,
            'total' => count($rows),
            'data' => $rows,
        ]);
    }

    public function insights(Request $request): JsonResponse
    {
        $status = in_array($request->input('status'), ['open', 'acknowledged', 'snoozed', 'all'], true)
            ? $request->input('status')
            : 'open';

        return response()->json($this->insightsData(
            $status,
            $request->filled('severity') ? (string) $request->input('severity') : null,
            $request->filled('type') ? (string) $request->input('type') : null,
            $this->bounded($request->integer('limit', 100), 1, 500),
        ));
    }

    public function servers(): JsonResponse
    {
        return response()->json($this->serversData());
    }

    public function serverMetrics(Request $request, Server $server): JsonResponse
    {
        $hours = $this->bounded($request->integer('hours', 24), 1, 720);

        $window = ServerMetric::query()
            ->where('server_id', $server->id)
            ->where('captured_at', '>=', now()->subHours($hours));

        $summary = (clone $window)
            ->selectRaw('COUNT(*) as points, AVG(cpu_percent) as cpu_avg, MAX(cpu_percent) as cpu_max, AVG(ram_percent) as ram_avg, MAX(ram_percent) as ram_max, AVG(disk_percent) as disk_avg, MAX(disk_percent) as disk_max, MAX(load_avg_1) as load_1_max')
            ->first();

        $latest = (clone $window)->orderByDesc('captured_at')->limit(12)->get()
            ->map(fn (ServerMetric $m) => $this->metricRow($m))
            ->values();

        return response()->json([
            'server' => ['id' => $server->id, 'name' => $server->name],
            'hours' => $hours,
            'summary' => [
                'points' => (int) ($summary->points ?? 0),
                'cpu_avg' => $this->round($summary->cpu_avg ?? null),
                'cpu_max' => $this->round($summary->cpu_max ?? null),
                'ram_avg' => $this->round($summary->ram_avg ?? null),
                'ram_max' => $this->round($summary->ram_max ?? null),
                'disk_avg' => $this->round($summary->disk_avg ?? null),
                'disk_max' => $this->round($summary->disk_max ?? null),
                'load_1_max' => $this->round($summary->load_1_max ?? null),
            ],
            'latest_points' => $latest,
        ]);
    }

    public function warmSites(): JsonResponse
    {
        return response()->json($this->warmSitesData());
    }

    public function warmRuns(Request $request, WarmSite $warmSite): JsonResponse
    {
        $runs = $warmSite->warmRuns()
            ->orderByDesc('started_at')
            ->limit($this->bounded($request->integer('limit', 20), 1, 100))
            ->get()
            ->map(fn (WarmRun $r) => $this->warmRunRow($r))
            ->values();

        return response()->json([
            'warm_site' => ['id' => $warmSite->id, 'name' => $warmSite->name, 'domain' => $warmSite->domain],
            'data' => $runs,
        ]);
    }

    public function deployments(Request $request): JsonResponse
    {
        $status = in_array($request->input('status'), ['pending', 'passed', 'failed'], true)
            ? $request->input('status')
            : null;

        return response()->json($this->deploymentsData(
            $this->bounded($request->integer('hours', 72), 1, 2160),
            $status,
            $this->bounded($request->integer('limit', 100), 1, 500),
        ));
    }

    public function heartbeats(): JsonResponse
    {
        return response()->json($this->heartbeatsData());
    }

    public function lighthouse(Request $request): JsonResponse
    {
        return response()->json($this->lighthouseData(
            $this->bounded($request->integer('below', 60), 1, 100),
            $this->bounded($request->integer('limit', 50), 1, 200),
        ));
    }

    // ------------------------------------------------------------------
    // Data builders
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function monitorsData(): array
    {
        $active = Monitor::query()->where('is_active', true)->get(['id', 'name', 'url', 'interval']);
        $paused = Monitor::query()->where('is_active', false)->orderBy('name')->get(['id', 'name', 'url']);

        // Bounded window: grouping the whole checks table would be a full scan.
        $lastChecks = MonitorCheck::query()
            ->where('checked_at', '>=', now()->subHours(6))
            ->selectRaw('monitor_id, MAX(checked_at) as last_checked_at')
            ->groupBy('monitor_id')
            ->pluck('last_checked_at', 'monitor_id');

        $stale = [];
        foreach ($active as $monitor) {
            $last = $lastChecks[$monitor->id] ?? null;
            $limit = max(15, ((int) $monitor->interval) * 3);
            $ageMinutes = $last ? (int) now()->parse($last)->diffInMinutes(now(), true) : null;

            if ($ageMinutes === null || $ageMinutes > $limit) {
                $stale[] = [
                    'id' => $monitor->id,
                    'name' => $monitor->name,
                    'url' => $monitor->url,
                    'last_checked_at' => $last ? now()->parse($last)->toIso8601String() : null,
                    'minutes_since_last_check' => $ageMinutes,
                ];
            }
        }

        $openIncidents = MonitorIncident::query()->whereNull('resolved_at')->count();

        return [
            'total' => $active->count() + $paused->count(),
            'active' => $active->count(),
            'paused' => $paused->map(fn (Monitor $m) => ['id' => $m->id, 'name' => $m->name, 'url' => $m->url])->values(),
            'down_now' => $openIncidents,
            'stale_checks' => $stale,
        ];
    }

    /** @return array<string, mixed> */
    private function incidentsData(int $hours, string $status, int $limit): array
    {
        $since = now()->subHours($hours);

        $query = MonitorIncident::query()
            ->with('monitor:id,name,url,site_id')
            ->orderByDesc('started_at');

        if ($status === 'open') {
            $query->whereNull('resolved_at');
        } elseif ($status === 'resolved') {
            $query->whereNotNull('resolved_at')->where('started_at', '>=', $since);
        } else {
            $query->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('started_at', '>=', $since));
        }

        $total = (clone $query)->count();
        $open = (clone $query)->whereNull('resolved_at')->count();

        $rows = $query->limit($limit)->get()->map(function (MonitorIncident $i): array {
            $end = $i->resolved_at ?? now();

            return [
                'id' => $i->id,
                'monitor_id' => $i->monitor_id,
                'monitor' => $i->monitor?->name,
                'url' => $i->monitor?->url,
                'cause' => $this->enumValue($i->cause),
                'severity' => $this->enumValue($i->severity),
                'started_at' => $i->started_at?->toIso8601String(),
                'resolved_at' => $i->resolved_at?->toIso8601String(),
                'is_open' => $i->resolved_at === null,
                'duration_minutes' => $i->started_at ? (int) $i->started_at->diffInMinutes($end, true) : null,
                'notes' => $i->notes,
                'response_body_excerpt' => $i->response_body_excerpt,
                'network_error_detail' => $i->network_error_detail,
            ];
        })->values();

        return [
            'window_hours' => $hours,
            'total' => $total,
            'open' => $open,
            'data' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function insightsData(string $status, ?string $severity, ?string $type, int $limit): array
    {
        $base = Insight::query();

        match ($status) {
            'open' => $base->unacknowledged()->notSnoozed(),
            'acknowledged' => $base->whereNotNull('acknowledged_at'),
            'snoozed' => $base->whereNotNull('snoozed_until')->where('snoozed_until', '>', now()),
            default => null,
        };

        $bySeverity = (clone $base)
            ->selectRaw('severity, COUNT(*) as n')
            ->groupBy('severity')
            ->pluck('n', 'severity');

        $byType = (clone $base)
            ->selectRaw('type, COUNT(*) as n')
            ->groupBy('type')
            ->orderByDesc('n')
            ->pluck('n', 'type');

        if ($severity !== null) {
            $base->where('severity', $severity);
        }
        if ($type !== null) {
            $base->where('type', $type);
        }

        // Critical first, then by impact.
        $rows = $base
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 WHEN 'opportunity' THEN 2 ELSE 3 END")
            ->orderByDesc('impact_score')
            ->orderByDesc('detected_at')
            ->limit($limit)
            ->get()
            ->map(InsightApiPresenter::present(...))->values();

        return [
            'status' => $status,
            'counts_by_severity' => $bySeverity,
            'counts_by_type' => $byType,
            'data' => $rows,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function serversData(): array
    {
        return Server::query()
            ->withCount('sites')
            ->orderBy('name')
            ->get()
            ->map(function (Server $server): array {
                $metric = $server->latestMetric();
                $age = $metric?->captured_at ? (int) $metric->captured_at->diffInMinutes(now(), true) : null;
                $alerts = $metric ? $this->serverAlerts($server, $metric) : [];

                if (! $server->is_active) {
                    $state = 'inactive';
                } elseif (! $server->hasMonitoringConfigured()) {
                    $state = 'not_configured';
                } elseif ($metric === null || $age === null || $age > self::SERVER_SILENT_MINUTES) {
                    $state = 'silent';
                } elseif (collect($alerts)->contains('level', 'critical')) {
                    $state = 'critical';
                } elseif ($alerts !== []) {
                    $state = 'warning';
                } else {
                    $state = 'ok';
                }

                return [
                    'id' => $server->id,
                    'name' => $server->name,
                    'is_active' => (bool) $server->is_active,
                    'state' => $state,
                    'sites_count' => (int) $server->sites_count,
                    'minutes_since_last_metric' => $age,
                    'latest' => $metric ? $this->metricRow($metric) : null,
                    'alerts' => $alerts,
                    'thresholds' => $server->thresholds(),
                ];
            })->values()->all();
    }

    /** @return array<string, mixed> */
    private function warmSitesData(): array
    {
        $sites = WarmSite::query()->with(['latestRun', 'latestCompletedRun'])->orderBy('name')->get();

        $rows = $sites->map(function (WarmSite $site): array {
            $frequency = max(1, (int) $site->frequency_minutes);
            $lastWarmed = $site->last_warmed_at;
            $overdue = $site->is_active
                && ($lastWarmed === null || $lastWarmed->lt(now()->subMinutes($frequency * 2 + 10)));

            return [
                'id' => $site->id,
                'name' => $site->name,
                'domain' => $site->domain,
                'mode' => $this->enumValue($site->mode),
                'is_active' => (bool) $site->is_active,
                'frequency_minutes' => $frequency,
                'last_warmed_at' => $lastWarmed?->toIso8601String(),
                'overdue' => $overdue,
                'latest_run' => $site->latestRun ? $this->warmRunRow($site->latestRun) : null,
                'latest_completed_run' => $site->latestCompletedRun ? $this->warmRunRow($site->latestCompletedRun) : null,
            ];
        })->values();

        return [
            'total' => $rows->count(),
            'active' => $rows->where('is_active', true)->count(),
            'disabled' => $rows->where('is_active', false)->pluck('name')->values(),
            'data' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function deploymentsData(int $hours, ?string $status, int $limit): array
    {
        // DeployEvent has no global team scope (webhook and jobs read it without a
        // user): filter explicitly. A user without a team sees no deployment.
        $teamId = auth()->user()?->team_id;

        $query = DeployEvent::query()
            ->forTeam($teamId === null ? null : (int) $teamId)
            ->where('deployed_at', '>=', now()->subHours($hours))
            ->orderByDesc('deployed_at');

        if ($status !== null) {
            $query->where('smoke_test_status', $status);
        }

        $counts = (clone $query)->reorder()->selectRaw('smoke_test_status as status, COUNT(*) as n')->groupBy('smoke_test_status')->pluck('n', 'status');

        $rows = $query->limit($limit)->get()->map(fn (DeployEvent $d): array => $this->deployRow($d))->values();

        // A failure only counts when it is the latest deployment of its application in the
        // window: one followed by a later, healthy deployment is "recovered" and stays out of
        // the overview verdict (it remains in `data`).
        $recovered = DeployEvent::query()
            ->forTeam($teamId === null ? null : (int) $teamId)
            ->where('deployed_at', '>=', now()->subHours($hours))
            ->orderByDesc('deployed_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (DeployEvent $d): string => (string) ($d->application_id ?? $d->application_name))
            ->flatMap(function ($events): array {
                if ($this->deployIsFailing($events->first())) {
                    return [];
                }

                return $events->skip(1)
                    ->filter(fn (DeployEvent $d): bool => $this->deployIsFailing($d))
                    ->map(fn (DeployEvent $d): array => $this->deployRow($d))
                    ->all();
            })
            ->values();

        return [
            'window_hours' => $hours,
            'counts_by_status' => $counts,
            'recovered_failures' => $recovered,
            'data' => $rows,
        ];
    }

    private function deployIsFailing(DeployEvent $d): bool
    {
        return $this->enumValue($d->smoke_test_status) === 'failed' || (bool) $d->rollback_triggered;
    }

    /** @return array<string, mixed> */
    private function deployRow(DeployEvent $d): array
    {
        $smoke = $this->enumValue($d->smoke_test_status);

        return [
            'id' => $d->id,
            'application_id' => $d->application_id,
            'application_name' => $d->application_name,
            'commit_sha' => $d->commit_sha ? substr($d->commit_sha, 0, 8) : null,
            'deployed_at' => $d->deployed_at?->toIso8601String(),
            'smoke_test_status' => $smoke,
            'rollback_triggered' => (bool) $d->rollback_triggered,
            'smoke_test_results' => $smoke === 'failed' ? $d->smoke_test_results : null,
        ];
    }

    /** @return array<string, mixed> */
    private function heartbeatsData(): array
    {
        $rows = Heartbeat::query()->orderBy('name')->get()->map(function (Heartbeat $h): array {
            return [
                'id' => $h->id,
                'name' => $h->name,
                'site_id' => $h->site_id,
                'is_active' => (bool) $h->is_active,
                'expected_period_minutes' => $h->expected_period_minutes,
                'grace_minutes' => $h->grace_minutes,
                'last_ping_at' => $h->last_ping_at?->toIso8601String(),
                'minutes_since_last_ping' => $h->minutesSinceLastPing(),
                'due_at' => $h->dueAt()?->toIso8601String(),
                'never_pinged' => $h->last_ping_at === null,
                'overdue' => $h->is_active && $h->isOverdue(),
                'alerted_at' => $h->alerted_at?->toIso8601String(),
            ];
        })->values();

        return [
            'total' => $rows->count(),
            'overdue' => $rows->where('overdue', true)->count(),
            'data' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function lighthouseData(int $below, int $limit): array
    {
        // Only monitors still audited, with a recent score: a stale score of a
        // monitor that left the audit (paused, disabled, /go/ guard) stays frozen
        // forever and would otherwise keep counting as "performance below".
        $maxAgeDays = max(1, (int) config('monitoring.lighthouse_report.max_age_days', 7));
        $auditedMonitors = fn ($q) => $q->where('is_active', true)->where('lighthouse_enabled', true);

        $latestIds = MonitorLighthouseScore::query()
            ->whereHas('monitor', $auditedMonitors)
            ->selectRaw('MAX(id) as id')
            ->groupBy('monitor_id')
            ->pluck('id');

        $scores = MonitorLighthouseScore::query()
            ->whereIn('id', $latestIds)
            ->where('scored_at', '>=', now()->subDays($maxAgeDays))
            ->with('monitor:id,name,url,expected_status_code')
            ->orderBy('performance')
            ->get()
            ->filter(fn (MonitorLighthouseScore $s) => $s->monitor !== null && LighthouseAuditability::isAuditable($s->monitor))
            ->values();

        $rows = $scores->filter(fn (MonitorLighthouseScore $s) => $s->performance !== null && $s->performance < $below)
            ->take($limit)
            ->map(fn (MonitorLighthouseScore $s): array => [
                'monitor_id' => $s->monitor_id,
                'monitor' => $s->monitor?->name,
                'url' => $s->monitor?->url,
                'performance' => $s->performance,
                'accessibility' => $s->accessibility,
                'best_practices' => $s->best_practices,
                'seo' => $s->seo,
                'lcp' => $s->lcp,
                'lcp_element' => $s->lcp_element,
                'cls' => $s->cls,
                'tbt' => $s->tbt,
                'scored_at' => $s->scored_at?->toIso8601String(),
            ])->values();

        return [
            'monitors_scored' => $scores->count(),
            'performance_below' => $below,
            'data' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function queuesData(): array
    {
        $failedTotal = null;
        $failed24h = null;

        if (Schema::hasTable('failed_jobs')) {
            $failedTotal = DB::table('failed_jobs')->count();
            $failed24h = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        }

        $lastCheck = MonitorCheck::query()->where('checked_at', '>=', now()->subHours(6))->max('checked_at');

        return [
            'failed_jobs_total' => $failedTotal,
            'failed_jobs_24h' => $failed24h,
            'minutes_since_last_monitor_check' => $lastCheck ? (int) now()->parse($lastCheck)->diffInMinutes(now(), true) : null,
        ];
    }

    // ------------------------------------------------------------------
    // Attention list
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $monitors
     * @param  array<string, mixed>  $incidents
     * @param  array<string, mixed>  $insights
     * @param  array<int, array<string, mixed>>  $servers
     * @param  array<string, mixed>  $warming
     * @param  array<string, mixed>  $deployments
     * @param  array<string, mixed>  $heartbeats
     * @param  array<string, mixed>  $lighthouse
     * @param  array<string, mixed>  $queues
     * @return array<int, array{severity: string, area: string, title: string, detail: string}>
     */
    private function buildAttention(array $monitors, array $incidents, array $insights, array $servers, array $warming, array $deployments, array $heartbeats, array $lighthouse, array $queues): array
    {
        $items = [];
        $add = function (string $severity, string $area, string $title, string $detail = '') use (&$items): void {
            $items[] = compact('severity', 'area', 'title', 'detail');
        };

        foreach ($incidents['data'] as $i) {
            if ($i['is_open']) {
                $add('critical', 'uptime', "Incident ouvert: {$i['monitor']}", "depuis {$i['duration_minutes']} min, cause: {$i['cause']}");
            }
        }

        foreach ($monitors['stale_checks'] as $m) {
            $age = $m['minutes_since_last_check'] === null ? 'aucun check depuis 6h' : "{$m['minutes_since_last_check']} min sans check";
            $add('warning', 'uptime', "Monitor sans check récent: {$m['name']}", $age);
        }

        foreach ($servers as $s) {
            if ($s['state'] === 'critical') {
                $add('critical', 'servers', "Serveur critique: {$s['name']}", collect($s['alerts'])->pluck('message')->implode(', '));
            } elseif ($s['state'] === 'warning') {
                $add('warning', 'servers', "Serveur en alerte: {$s['name']}", collect($s['alerts'])->pluck('message')->implode(', '));
            } elseif ($s['state'] === 'silent') {
                $add('critical', 'servers', "Serveur muet: {$s['name']}", 'aucune métrique reçue récemment (agent arrêté ou serveur down)');
            } elseif ($s['state'] === 'not_configured') {
                $add('info', 'servers', "Serveur sans monitoring: {$s['name']}", 'ni agent ni token Dokploy configuré');
            }
        }

        foreach ($warming['data'] as $w) {
            if ($w['is_active'] && $w['overdue']) {
                $add('warning', 'warming', "Cache warming en retard: {$w['name']}", 'dernier passage '.($w['last_warmed_at'] ?? 'jamais'));
            }
            $run = $w['latest_run'];
            if ($w['is_active'] && $run && $run['status'] === 'failed') {
                $add('warning', 'warming', "Dernier warming en échec: {$w['name']}", (string) ($run['error_message'] ?? ''));
            } elseif ($w['is_active'] && $run && $run['urls_total'] > 0 && $run['urls_error'] / $run['urls_total'] > 0.1) {
                $add('warning', 'warming', "Warming avec erreurs: {$w['name']}", "{$run['urls_error']}/{$run['urls_total']} URLs en erreur");
            }
        }

        $recoveredIds = $deployments['recovered_failures']->pluck('id')->all();
        $reportedApps = [];
        foreach ($deployments['data'] as $d) {
            $app = (string) ($d['application_id'] ?? $d['application_name']);
            $failing = $d['smoke_test_status'] === 'failed' || $d['rollback_triggered'];
            if (! $failing || in_array($d['id'], $recoveredIds, true) || isset($reportedApps[$app])) {
                continue;
            }
            $reportedApps[$app] = true;
            $detail = collect([
                $d['commit_sha'] ? "commit {$d['commit_sha']}" : null,
                "smoke tests {$d['smoke_test_status']}",
                $d['rollback_triggered'] ? 'rollback déclenché' : null,
            ])->filter()->implode(', ');
            $add('critical', 'deployments', "Déploiement KO: {$d['application_name']}", $detail);
        }

        foreach ($heartbeats['data'] as $h) {
            if ($h['overdue']) {
                $add('warning', 'heartbeats', "Heartbeat manqué: {$h['name']}", "{$h['minutes_since_last_ping']} min depuis le dernier ping");
            }
        }

        foreach ($insights['data'] as $i) {
            if (in_array($i['severity'], ['critical', 'warning'], true)) {
                $add($i['severity'], 'insights', (string) $i['title'], (string) $i['type'].($i['site'] ? " ({$i['site']})" : ''));
            }
        }

        foreach ($lighthouse['data'] as $l) {
            $add('info', 'lighthouse', "Performance Lighthouse faible: {$l['monitor']}", "score {$l['performance']}/100");
        }

        if (($queues['failed_jobs_24h'] ?? 0) > 0) {
            $add('warning', 'queues', "Jobs en échec: {$queues['failed_jobs_24h']} sur 24h", "total: {$queues['failed_jobs_total']}");
        }
        if (($queues['minutes_since_last_monitor_check'] ?? 0) > 15 || $queues['minutes_since_last_monitor_check'] === null) {
            $add('critical', 'queues', 'Aucun check de monitor récent', 'le scheduler ou le worker semble arrêté');
        }

        $order = ['critical' => 0, 'warning' => 1, 'info' => 2];
        usort($items, fn (array $a, array $b): int => ($order[$a['severity']] ?? 3) <=> ($order[$b['severity']] ?? 3));

        return $items;
    }

    /** @param array<int, array{severity: string}> $attention */
    private function verdict(array $attention): string
    {
        $severities = array_column($attention, 'severity');

        return match (true) {
            in_array('critical', $severities, true) => 'critical',
            in_array('warning', $severities, true) => 'warning',
            default => 'ok',
        };
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array<int, array{metric: string, level: string, value: float, message: string}> */
    private function serverAlerts(Server $server, ServerMetric $metric): array
    {
        $thresholds = $server->thresholds();
        $alerts = [];

        foreach (['cpu', 'ram', 'disk'] as $key) {
            $value = (float) $metric->{$key.'_percent'};
            $critical = $thresholds[$key.'_critical'] ?? null;
            $warning = $thresholds[$key.'_warning'] ?? null;

            if ($critical !== null && $value >= (float) $critical) {
                $alerts[] = ['metric' => $key, 'level' => 'critical', 'value' => $value, 'message' => strtoupper($key)." {$value}% (critique ≥ {$critical}%)"];
            } elseif ($warning !== null && $value >= (float) $warning) {
                $alerts[] = ['metric' => $key, 'level' => 'warning', 'value' => $value, 'message' => strtoupper($key)." {$value}% (alerte ≥ {$warning}%)"];
            }
        }

        return $alerts;
    }

    /** @return array<string, mixed> */
    private function metricRow(ServerMetric $m): array
    {
        return [
            'captured_at' => $m->captured_at?->toIso8601String(),
            'cpu_percent' => (float) $m->cpu_percent,
            'ram_percent' => (float) $m->ram_percent,
            'ram_used_mb' => $m->ram_used_mb,
            'ram_total_mb' => $m->ram_total_mb,
            'disk_percent' => (float) $m->disk_percent,
            'disk_used_gb' => $m->disk_used_gb,
            'disk_total_gb' => $m->disk_total_gb,
            'load_avg_1' => $m->load_avg_1 !== null ? (float) $m->load_avg_1 : null,
            'load_avg_5' => $m->load_avg_5 !== null ? (float) $m->load_avg_5 : null,
            'load_avg_15' => $m->load_avg_15 !== null ? (float) $m->load_avg_15 : null,
        ];
    }

    /** @return array<string, mixed> */
    private function warmRunRow(WarmRun $r): array
    {
        return [
            'id' => $r->id,
            'status' => $this->enumValue($r->status),
            'started_at' => $r->started_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            'duration_seconds' => $r->duration_seconds,
            'urls_total' => (int) $r->urls_total,
            'urls_hit' => (int) $r->urls_hit,
            'urls_miss' => (int) $r->urls_miss,
            'urls_error' => (int) $r->urls_error,
            'hit_ratio' => $r->hit_ratio,
            'first_access_hit_ratio' => $r->first_access_hit_ratio,
            'verify_total' => $r->verify_total,
            'verify_hit' => $r->verify_hit,
            'avg_response_ms' => $r->avg_response_ms,
            'error_message' => $r->error_message,
        ];
    }

    private function enumValue(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    private function bounded(int $value, int $min, int $max): int
    {
        return min(max($value, $min), $max);
    }

    private function round(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }
}
