<?php

namespace App\Http\Controllers;

use App\Services\NightViewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NightViewController extends Controller
{
    /** The page, or the board alone in JSON: an open page asks for it again every few seconds. */
    public function __invoke(Request $request, NightViewService $night): Response|JsonResponse
    {
        if ($request->wantsJson() && ! $request->hasHeader('X-Inertia')) {
            return response()->json($night->board($request->user()->team));
        }

        return Inertia::render('Night', [
            'board' => $night->board($request->user()->team),
        ]);
    }
}
