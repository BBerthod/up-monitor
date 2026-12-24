<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListPageRevenueRequest;
use App\Models\Site;
use App\Services\Seo\PageRevenueReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

class PageRevenueApiController extends Controller
{
    public function __invoke(ListPageRevenueRequest $request, Site $site, PageRevenueReport $report): JsonResponse
    {
        $rows = $report->rows($site, $request->fromDate(), $request->toDate());
        $page = $request->integer('page', 1);
        $perPage = $request->perPage();

        $paginator = new LengthAwarePaginator(array_map(fn (array $row): array => [
            'page_path' => $row['page_path'],
            'sessions' => $row['sessions'],
            'key_events' => $row['key_events'],
            'total_revenue' => number_format($row['total_revenue'], 4, '.', ''),
            'ad_revenue' => number_format($row['ad_revenue'], 4, '.', ''),
            'currency' => $row['currency'],
            'adsense_revenue' => $row['adsense_revenue'] === null ? null : number_format($row['adsense_revenue'], 4, '.', ''),
            'adsense_currency' => $row['adsense_currency'],
        ], array_slice($rows, ($page - 1) * $perPage, $perPage)), count($rows), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return JsonResource::collection($paginator)->response();
    }
}
