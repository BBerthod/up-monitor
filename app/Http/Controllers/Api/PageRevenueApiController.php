<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListPageRevenueRequest;
use App\Models\PageRevenueDaily;
use App\Models\Site;
use Illuminate\Http\JsonResponse;

class PageRevenueApiController extends Controller
{
    public function __invoke(ListPageRevenueRequest $request, Site $site): JsonResponse
    {
        $rows = PageRevenueDaily::query()->where('site_id', $site->id)
            ->whereBetween('day', [$request->fromDate()->toDateString(), $request->toDate()->toDateString()])
            ->select('page_path')
            ->selectRaw('SUM(sessions) AS sessions, SUM(key_events) AS key_events, SUM(total_revenue) AS total_revenue, SUM(ad_revenue) AS ad_revenue')
            ->selectRaw('CASE WHEN COUNT(DISTINCT currency) = 1 THEN MAX(currency) ELSE NULL END AS currency')
            ->groupBy('page_path')
            ->orderByRaw('SUM(total_revenue + ad_revenue) DESC')->orderBy('page_path')
            ->limit($request->integer('limit', 100))->get();

        return response()->json(['data' => $rows->map(fn (PageRevenueDaily $row): array => [
            'page_path' => $row->page_path,
            'sessions' => $row->sessions,
            'key_events' => $row->key_events,
            'total_revenue' => $row->total_revenue,
            'ad_revenue' => $row->ad_revenue,
            'currency' => $row->currency,
        ])]);
    }
}
