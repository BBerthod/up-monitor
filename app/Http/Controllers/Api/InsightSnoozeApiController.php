<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Presenters\InsightApiPresenter;
use App\Models\Insight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class InsightSnoozeApiController extends Controller
{
    private const MAX_DAYS = 180;

    /** ISO 8601: a date, or a date-time with its offset (`+02:00` or `Z`). */
    private const FORMATS = 'Y-m-d,Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    public function snooze(Request $request, Insight $insight): JsonResponse
    {
        $this->authorize('update', $insight);

        $latest = now()->addDays(self::MAX_DAYS)->toIso8601String();

        $validated = $request->validate([
            'until' => ['bail', 'required', 'date_format:'.self::FORMATS, 'after:now', 'before_or_equal:'.$latest],
        ]);

        // Eloquent stores the wall clock time and drops the offset: convert first.
        $insight->snooze(Carbon::parse($validated['until'])->setTimezone(config('app.timezone')));

        return response()->json(InsightApiPresenter::present($insight));
    }

    public function unsnooze(Insight $insight): JsonResponse
    {
        $this->authorize('update', $insight);

        $insight->unsnooze();

        return response()->json(InsightApiPresenter::present($insight));
    }
}
