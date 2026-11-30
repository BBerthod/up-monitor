<?php

namespace App\Http\Controllers;

use App\Models\MonitorReport;
use App\Services\MonitorReportOverviewService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pages of the /monitor skill run history. The props are built by
 * MonitorReportOverviewService; the team scope turns another team's report
 * into a 404 at route binding.
 */
class MonitorReportPageController extends Controller
{
    public function __construct(private readonly MonitorReportOverviewService $overview) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', MonitorReport::class);

        return Inertia::render('MonitorReports/Index', $this->overview->index(
            $this->overview->normalizePeriod($request->query('days')),
        ));
    }

    public function show(MonitorReport $monitorReport): Response
    {
        $this->authorize('view', $monitorReport);

        return Inertia::render('MonitorReports/Show', $this->overview->show($monitorReport));
    }
}
