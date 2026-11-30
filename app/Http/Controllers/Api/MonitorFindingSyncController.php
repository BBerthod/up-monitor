<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SyncMonitorFindingsRequest;
use App\Services\MonitorFindingSyncService;
use Illuminate\Http\JsonResponse;

/**
 * Full sync of a /monitor run: every finding of the run's sites becomes (or
 * stays) an insight that can be acknowledged or snoozed in Up, and the state of
 * each one is returned so the report can set acknowledged findings aside.
 *
 * Multi-tenant isolation: the team is the token's; sites are resolved by domain
 * inside that team only.
 */
class MonitorFindingSyncController extends Controller
{
    public function sync(SyncMonitorFindingsRequest $request, MonitorFindingSyncService $service): JsonResponse
    {
        $data = $service->sync($request->user()->team_id, $request->validated());

        // An empty PHP array encodes as [], the contract wants an object.
        $data['states'] = (object) $data['states'];

        return response()->json(['data' => $data]);
    }
}
