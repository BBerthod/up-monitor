<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BatchSiteMilestonesRequest;
use App\Http\Requests\ListSiteMilestonesRequest;
use App\Http\Requests\StoreSiteMilestoneRequest;
use App\Http\Requests\UpdateSiteMilestoneRequest;
use App\Http\Resources\SiteMilestoneResource;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Services\SiteMilestoneService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class SiteMilestoneApiController extends Controller
{
    public function index(ListSiteMilestonesRequest $request, Site $site): AnonymousResourceCollection
    {
        $this->authorize('view', $site);

        $milestones = ($request->boolean('include_global', true)
            ? SiteMilestone::query()->forSiteWithGlobal($site)
            : SiteMilestone::query()->where('team_id', $site->team_id)->where('site_id', $site->id))
            ->between($request->input('from'), $request->input('to'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 100));

        // Share one series across this page; resources never query per milestone.
        $page = $milestones->getCollection();
        $rows = $page->isEmpty() ? collect() : \App\Models\SeoDaily::query()
            ->where('site_id', $site->id)
            ->where('engine', \App\Enums\SearchEngine::BING->value)
            ->whereBetween('day', [
                $page->min('occurred_on')->copy()->subDays(\App\Services\MilestoneImpactService::WINDOW_DAYS)->toDateString(),
                $page->max('occurred_on')->copy()->addDays(\App\Services\MilestoneImpactService::MIN_AGE_DAYS - 1)->toDateString(),
            ])->get();
        $page->each(fn ($milestone) => $milestone->setRelation('bingSeries', $rows));

        return SiteMilestoneResource::collection($milestones);
    }

    public function store(StoreSiteMilestoneRequest $request, Site $site, SiteMilestoneService $milestones): JsonResponse
    {
        $this->authorize('update', $site);

        $milestone = $milestones->create($site, $request->validated());

        return (new SiteMilestoneResource($milestone))->response()->setStatusCode(201);
    }

    public function batch(BatchSiteMilestonesRequest $request, Site $site, SiteMilestoneService $milestones): JsonResponse
    {
        $this->authorize('update', $site);

        return response()->json($milestones->batch($site, $request->validated('milestones')));
    }

    public function update(UpdateSiteMilestoneRequest $request, SiteMilestone $milestone): SiteMilestoneResource
    {
        $this->authorize('update', $milestone);

        $milestone->update($request->validated());

        return new SiteMilestoneResource($milestone);
    }

    public function destroy(SiteMilestone $milestone): Response
    {
        $this->authorize('delete', $milestone);

        $milestone->delete();

        return response()->noContent();
    }
}
