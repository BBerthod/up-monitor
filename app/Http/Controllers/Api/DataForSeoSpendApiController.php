<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListDataForSeoSpendRequest;
use App\Models\DataForSeoSpend;
use App\Services\DataForSeo\DataForSeoSpendReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

class DataForSeoSpendApiController extends Controller
{
    public function __invoke(ListDataForSeoSpendRequest $request, DataForSeoSpendReport $report): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        $month = $request->month();
        $rows = $report->rows($teamId, $month, $request->integer('per_page', 100))->withQueryString()
            ->through(fn (DataForSeoSpend $spend): array => [
                'id' => $spend->id,
                'endpoint' => $spend->endpoint,
                'site_id' => $spend->site_id,
                'provider_task_id' => $spend->provider_task_id,
                'tasks' => $spend->tasks,
                'rows' => $spend->row_count,
                'cost_usd' => $spend->cost_usd,
                'estimated' => $spend->estimated,
                'spent_at' => $spend->spent_at->toIso8601String(),
            ]);

        return JsonResource::collection($rows)->additional(['summary' => $report->summary($teamId, $month)])->response();
    }
}
