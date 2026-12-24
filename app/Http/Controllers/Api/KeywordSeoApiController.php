<?php

namespace App\Http\Controllers\Api;

use App\Enums\InsightDomain;
use App\Http\Controllers\Controller;
use App\Http\Requests\KeywordSeoHistoryRequest;
use App\Http\Requests\ListSeoInsightsRequest;
use App\Http\Requests\ListTrackedKeywordsRequest;
use App\Http\Requests\ReadKeywordSeoRequest;
use App\Http\Requests\SerpHealthRequest;
use App\Http\Requests\SerpReportRequest;
use App\Http\Resources\SeoInsightResource;
use App\Http\Resources\SerpSnapshotResource;
use App\Http\Resources\TrackedKeywordDailyResource;
use App\Http\Resources\TrackedKeywordResource;
use App\Models\Insight;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\AiOverviewPresenceReport;
use App\Services\Serp\SerpCompetitorReport;
use App\Services\Serp\SerpTrackingHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class KeywordSeoApiController extends Controller
{
    public function index(ListTrackedKeywordsRequest $request, Site $site): AnonymousResourceCollection
    {
        $query = $site->trackedKeywords()->with('latestSnapshot');
        foreach (['market', 'tier', 'active', 'is_target'] as $filter) {
            if ($request->has($filter)) {
                $query->where($filter, $request->validated($filter));
            }
        }

        if ($request->filled('q')) {
            // An explicit escape character works with both SQLite and PostgreSQL.
            $pattern = '%'.str_replace(['!', '\\', '%', '_'], ['!!', '!\\', '!%', '!_'], $request->string('q')->toString()).'%';
            $query->whereRaw("keyword LIKE ? ESCAPE '!'", [$pattern]);
        }

        return TrackedKeywordResource::collection($query
            ->orderByRaw('CASE WHEN last_position IS NULL THEN 1 ELSE 0 END')
            ->orderBy('last_position')->orderBy('keyword')->orderBy('id')
            ->paginate($request->integer('per_page', 50))->withQueryString());
    }

    public function history(KeywordSeoHistoryRequest $request, TrackedKeyword $trackedKeyword): JsonResponse
    {
        $daily = $trackedKeyword->daily()
            ->whereBetween('day', [$request->fromDate()->toDateString(), $request->toDate()->toDateString()])
            ->orderBy('day')->get();
        $snapshots = $trackedKeyword->snapshots()
            ->whereBetween('checked_at', [$request->fromDate(), $request->toDate()->endOfDay()])
            ->orderBy('checked_at')->orderBy('id')->get();

        return response()->json([
            'keyword' => new TrackedKeywordResource($trackedKeyword),
            'gsc_daily' => TrackedKeywordDailyResource::collection($daily),
            'serp' => SerpSnapshotResource::collection($snapshots),
        ]);
    }

    public function latest(ReadKeywordSeoRequest $request, TrackedKeyword $trackedKeyword): SerpSnapshotResource
    {
        $snapshot = $trackedKeyword->latestSnapshot()
            ->with(['results' => fn ($query) => $query->orderBy('rank_absolute')->orderBy('id')])
            ->firstOrFail();

        return new SerpSnapshotResource($snapshot);
    }

    public function health(SerpHealthRequest $request, Site $site, SerpTrackingHealth $health): JsonResponse
    {
        return response()->json(['data' => $health->forSite($site,
            $request->has('min_impressions') ? $request->integer('min_impressions') : null)]);
    }

    public function competitors(SerpReportRequest $request, Site $site, SerpCompetitorReport $report): JsonResponse
    {
        return response()->json(['data' => $report->forSite($site, $request->integer('days', 28), $request->integer('limit', 20))]);
    }

    public function aiOverviews(SerpReportRequest $request, Site $site, AiOverviewPresenceReport $report): JsonResponse
    {
        return response()->json(['data' => $report->forSite($site, $request->integer('days', 28))]);
    }

    public function insights(ListSeoInsightsRequest $request, Site $site): AnonymousResourceCollection
    {
        $query = Insight::query()
            ->where('site_id', $site->id)
            ->whereIn('type', InsightDomain::typesForDomain(InsightDomain::SEO_BUSINESS))
            ->where('detected_at', '>=', now()->subDays($request->integer('days', 90)))
            ->when(! $request->boolean('include_acknowledged'), fn ($query) => $query->whereNull('acknowledged_at'))
            ->orderByDesc('detected_at')->orderByDesc('id');

        return SeoInsightResource::collection($query->paginate($request->integer('per_page', 50))->withQueryString());
    }
}
