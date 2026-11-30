<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListTrackedPageMetricsRequest;
use App\Models\Site;
use App\Models\UrlBacklinkSnapshot;
use App\Models\UrlCruxSnapshot;
use App\Models\UrlIndexState;
use App\Services\Seo\TrackedPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class TrackedPageMetricsApiController extends Controller
{
    public function indexStates(ListTrackedPageMetricsRequest $request, Site $site, TrackedPages $pages): JsonResponse
    {
        return $this->listing($request, $site, $pages, UrlIndexState::query(), 'inspected_at');
    }

    public function crux(ListTrackedPageMetricsRequest $request, Site $site, TrackedPages $pages): JsonResponse
    {
        return $this->listing($request, $site, $pages, UrlCruxSnapshot::query(), 'captured_at');
    }

    public function backlinks(ListTrackedPageMetricsRequest $request, Site $site, TrackedPages $pages): JsonResponse
    {
        return $this->listing($request, $site, $pages, UrlBacklinkSnapshot::query(), 'captured_at');
    }

    private function listing(ListTrackedPageMetricsRequest $request, Site $site, TrackedPages $pages, Builder $query, string $timestamp): JsonResponse
    {
        $query->where('site_id', $site->id);
        if ($request->filled('url')) {
            $url = TrackedPages::normalize($request->string('url')->toString());
            $query->where('url_hash', hash('sha256', $url ?? ''));
        } else {
            $hashes = $pages->forSite($site)->map(fn (string $url): string => hash('sha256', $url));
            $query->whereIn('url_hash', $hashes)->latestPerUrl($timestamp);
        }

        return response()->json($query->orderByDesc($timestamp)->orderByDesc('id')->paginate($request->integer('per_page', 50))->withQueryString());
    }
}
