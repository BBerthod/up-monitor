<?php

namespace App\Http\Controllers\Api;

use App\Enums\SiteTrackingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SiteKpiHistoryRequest;
use App\Http\Requests\StoreSiteRequest;
use App\Http\Requests\UpdateSiteRequest;
use App\Http\Resources\SiteResource;
use App\Models\Site;
use App\Services\SearchClicksService;
use App\Services\SiteKpiHistoryService;
use App\Services\SiteTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SiteApiController extends Controller
{
    /** Handled by SiteTrackingService, never mass-assigned from the request. */
    private const TRACKING_FIELDS = ['tracking_status', 'tracking_reason'];

    public function index(Request $request, SearchClicksService $searchClicks): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Site::class);

        // BelongsToTeam global scope ensures only the authenticated team's sites are returned.
        $request->validate([
            'tracking' => ['nullable', 'string', Rule::enum(SiteTrackingStatus::class)],
        ]);

        // No tracking filter by default: set-aside sites stay in the list.
        $sites = Site::query()
            ->withCount('monitors')
            ->when(
                $request->filled('tracking'),
                fn ($query) => $query->where('tracking_status', $request->string('tracking')->toString()),
            )
            ->latest()
            ->paginate($request->integer('per_page', 15));

        // One grouped query for the whole page, read by SiteResource.
        $searchClicks = $searchClicks->forSites($sites->pluck('id'));
        $sites->each(fn (Site $site) => $site->setAttribute('search_clicks', $searchClicks[$site->id]));

        return SiteResource::collection($sites);
    }

    public function show(Site $site): SiteResource
    {
        $this->authorize('view', $site);

        $site->loadCount('monitors');

        return new SiteResource($site);
    }

    public function kpis(SiteKpiHistoryRequest $request, Site $site, SiteKpiHistoryService $history): JsonResponse
    {
        $this->authorize('view', $site);

        return response()->json([
            'data' => $history->history($site, $request->integer('days', 90), $request->metricKeys()),
        ]);
    }

    public function store(StoreSiteRequest $request, SiteTrackingService $tracking): JsonResponse
    {
        $validated = $request->validated();

        $site = Site::create(array_merge(Arr::except($validated, self::TRACKING_FIELDS), [
            'team_id' => $request->user()->team_id,
        ]));
        $tracking->changeFromInput($site, $validated);

        return (new SiteResource($site))->response()->setStatusCode(201);
    }

    public function update(UpdateSiteRequest $request, Site $site, SiteTrackingService $tracking): SiteResource
    {
        $this->authorize('update', $site);

        $validated = $request->validated();

        $site->update(Arr::except($validated, self::TRACKING_FIELDS));
        $tracking->changeFromInput($site, $validated);

        return new SiteResource($site);
    }

    public function destroy(Site $site): Response
    {
        $this->authorize('delete', $site);

        $site->delete();

        return response()->noContent();
    }
}
