<?php

namespace App\Http\Controllers\Api;

use App\Enums\RecommendationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\BatchSiteRecommendationsRequest;
use App\Http\Requests\ListSiteRecommendationsRequest;
use App\Http\Requests\UpdateSiteRecommendationStatusRequest;
use App\Http\Resources\SiteRecommendationResource;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Services\SiteRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class SiteRecommendationApiController extends Controller
{
    /** Recommendations of one site, best first. */
    public function index(ListSiteRecommendationsRequest $request, Site $site): AnonymousResourceCollection
    {
        $this->authorize('view', $site);

        $recommendations = SiteRecommendation::query()
            ->where('site_id', $site->id)
            ->where('team_id', $site->team_id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->ranked()
            ->paginate($request->integer('per_page', 100));

        $recommendations->getCollection()->each->setRelation('site', $site);

        return SiteRecommendationResource::collection($recommendations);
    }

    /** Every recommendation of the team, so the analysis can reread what is already open. */
    public function teamIndex(ListSiteRecommendationsRequest $request): AnonymousResourceCollection
    {
        $recommendations = SiteRecommendation::query()
            ->where('team_id', $request->user()->team_id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->when($request->filled('site_id'), fn ($q) => $q->where('site_id', $request->integer('site_id')))
            ->with('site')
            ->ranked()
            ->paginate($request->integer('per_page', 100));

        return SiteRecommendationResource::collection($recommendations);
    }

    public function store(\App\Http\Requests\StoreSiteRecommendationRequest $request, Site $site, SiteRecommendationService $recommendations): JsonResponse
    {
        $this->authorize('update', $site);
        $seenOn = $request->filled('seen_on') ? Carbon::parse($request->validated('seen_on')) : now();
        $counts = $recommendations->sync($site, [$request->validated()], $request->validated('run_id'), $seenOn, preserveMissing: true);
        $row = SiteRecommendation::query()->where('site_id', $site->id)
            ->where('kind', $request->validated('kind'))
            ->where('title_key', SiteRecommendationService::normalizeTitle($request->validated('title')))->firstOrFail();

        return (new SiteRecommendationResource($row->load('site')))->response()->setStatusCode($counts['created'] > 0 ? 201 : 200);
    }

    public function batch(BatchSiteRecommendationsRequest $request, Site $site, SiteRecommendationService $recommendations): JsonResponse
    {
        $this->authorize('update', $site);

        $seenOn = $request->filled('seen_on') ? Carbon::createFromFormat('Y-m-d', $request->string('seen_on')->toString()) : now();

        return response()->json($recommendations->sync(
            $site,
            $request->validated('recommendations'),
            $request->validated('run_id'),
            $seenOn,
        ));
    }

    public function update(UpdateSiteRecommendationStatusRequest $request, SiteRecommendation $recommendation, SiteRecommendationService $recommendations): SiteRecommendationResource
    {
        $this->authorize('update', $recommendation);

        $recommendations->setStatus($recommendation, RecommendationStatus::from($request->validated('status')));

        return new SiteRecommendationResource($recommendation->load('site'));
    }
}
