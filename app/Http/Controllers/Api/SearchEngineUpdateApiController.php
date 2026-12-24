<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListSearchEngineUpdatesRequest;
use App\Models\SearchEngineUpdate;
use Illuminate\Http\JsonResponse;

class SearchEngineUpdateApiController extends Controller
{
    public function __invoke(ListSearchEngineUpdatesRequest $request): JsonResponse
    {
        $updates = SearchEngineUpdate::query()
            ->whereBetween('started_at', [$request->fromDate(), $request->toDate()->endOfDay()])
            ->orderByDesc('started_at')->orderByDesc('id')->get();

        return response()->json(['data' => $updates]);
    }
}
