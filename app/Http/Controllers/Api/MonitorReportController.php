<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListMonitorReportsRequest;
use App\Http\Requests\StoreMonitorReportRequest;
use App\Http\Resources\MonitorReportResource;
use App\Models\MonitorReport;
use App\Models\Site;
use App\Services\MonitorReportOverviewService;
use App\Services\MonitorReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * History of the runs of the external /monitor skill.
 *
 * Idempotent on (team, run_id): a second POST of the same run overwrites it.
 * Multi-tenant: team_id comes from the authenticated user, never the body.
 */
class MonitorReportController extends Controller
{
    public function __construct(
        private MonitorReportService $service,
        private MonitorReportOverviewService $overview,
    ) {}

    public function index(ListMonitorReportsRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', MonitorReport::class);

        // The payload column is left out: the list stays light.
        $query = MonitorReport::query()
            ->select([
                'id', 'team_id', 'run_id', 'run_at', 'scope', 'organization', 'verdict',
                'counts', 'artifact_url', 'site_aliases', 'created_at', 'updated_at',
            ])
            ->orderByDesc('run_at')
            ->orderByDesc('id');

        if ($request->filled('site')) {
            // The team scope on Site turns another team's id into a 404.
            $site = Site::findOrFail($request->integer('site'));
            $this->authorize('view', $site);

            $query->whereJsonContains('site_aliases', $site->alias);
        }

        if ($request->filled('since')) {
            $query->where('run_at', '>=', $request->date('since'));
        }

        return MonitorReportResource::collection($query->limit($request->integer('limit', 20))->get());
    }

    public function show(MonitorReport $monitorReport): MonitorReportResource
    {
        $this->authorize('view', $monitorReport);

        return (new MonitorReportResource($monitorReport))
            ->withChanges($this->overview->changesFor($monitorReport));
    }

    public function store(StoreMonitorReportRequest $request): JsonResponse
    {
        $this->authorize('create', MonitorReport::class);

        [$report, $created] = $this->service->upsert($request->user()->team_id, $request->validated());

        return (new MonitorReportResource($report))->response()->setStatusCode($created ? 201 : 200);
    }
}
