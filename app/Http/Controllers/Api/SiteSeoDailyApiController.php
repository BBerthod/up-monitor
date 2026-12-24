<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListSeoDailyRequest;
use App\Http\Resources\SeoDailyResource;
use App\Models\Site;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SiteSeoDailyApiController extends Controller
{
    public function index(ListSeoDailyRequest $request, Site $site): AnonymousResourceCollection
    {
        $this->authorize('view', $site);

        $rows = $site->seoDaily()
            ->when($request->engine() !== null, fn ($q) => $q->where('engine', $request->engine()->value))
            ->whereBetween('day', [$request->fromDate()->toDateString(), $request->toDate()->toDateString()])
            ->orderBy('day')
            ->orderBy('engine')
            ->get();

        return SeoDailyResource::collection($rows);
    }
}
