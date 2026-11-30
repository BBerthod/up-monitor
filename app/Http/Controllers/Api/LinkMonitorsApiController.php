<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Triggers the sites:link-monitors command on demand, instead of waiting for
 * the scheduled 02:45 run.
 *
 * Useful right after adding monitors or sites to attribute monitors to their
 * site (sets monitor.site_id by matching the monitor host to a site's domains).
 */
class LinkMonitorsApiController extends Controller
{
    public function link(Request $request): JsonResponse
    {
        // Scoped to the caller's team: the command otherwise walks every team
        // and prints their monitor names and URLs.
        $teamId = $request->user()->team_id;
        abort_if($teamId === null, 403);

        // Run synchronously — the command is fast (a handful of monitors) and the
        // caller wants the result immediately. Capture the textual output.
        Artisan::call('sites:link-monitors', ['--team' => $teamId]);

        return response()->json([
            'dispatched' => true,
            'output' => Artisan::output(),
        ], 200);
    }
}
