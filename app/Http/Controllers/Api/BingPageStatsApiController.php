<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListBingPageStatsRequest;
use App\Models\BingPageStat;
use App\Models\Site;
use App\Support\PageUrlKey;
use Illuminate\Http\JsonResponse;

class BingPageStatsApiController extends Controller
{
    public function __invoke(ListBingPageStatsRequest $request, Site $site): JsonResponse
    {
        $paginator = $site->bingPageStats()
            // Matched on the normalised URL, so www and a trailing slash do not matter.
            ->when($request->filled('page_url'), fn ($q) => $q->where('page_hash', PageUrlKey::hash($request->string('page_url')->toString())))
            ->when($request->filled('from'), fn ($q) => $q->where('week', '>=', $request->string('from')->toString()))
            ->when($request->filled('to'), fn ($q) => $q->where('week', '<=', $request->string('to')->toString()))
            ->orderByDesc('week')
            ->orderBy('page')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 100))
            ->withQueryString()
            ->through(fn (BingPageStat $row): array => [
                'page' => $row->page,
                'week' => $row->week->toDateString(),
                'clicks' => $row->clicks,
                'impressions' => $row->impressions,
                'avg_click_position' => $row->avg_click_position,
                'avg_impression_position' => $row->avg_impression_position,
            ]);

        return response()->json($paginator);
    }
}
