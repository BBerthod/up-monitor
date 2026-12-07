<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateTrackedKeywordRequest;
use App\Http\Resources\TrackedKeywordResource;
use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrackedKeywordUpdateController extends Controller
{
    public function __invoke(UpdateTrackedKeywordRequest $request): TrackedKeywordResource
    {
        $site = $request->trackedSite();
        $tier = $request->validated('tier');

        $keyword = DB::transaction(function () use ($request, $site, $tier): TrackedKeyword {
            // Same site lock as the import, so the cap check cannot race it.
            Site::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();
            $keyword = $site->trackedKeywords()->whereKey((string) $request->route('trackedKeyword'))->firstOrFail();

            // Leaving the paused tier takes an active slot back; the other changes keep the count as it is.
            if ($keyword->active && $keyword->tier === 'paused' && $tier !== 'paused') {
                $cap = (int) config('monitoring.keyword_serp.weekly_cap_per_site', 100);
                $left = max(0, $cap - $site->trackedKeywords()->where('active', true)->where('tier', '!=', 'paused')->count());
                if ($left < 1) {
                    throw ValidationException::withMessages(['tier' => sprintf(
                        'A site can have at most %d active keywords: this import needs %d more, %d left.', $cap, 1, $left,
                    )]);
                }
            }

            if ($keyword->tier !== $tier) {
                // Locked like a change made in the interface, so the tier planner does not undo it.
                $keyword->update(['tier' => $tier, 'tier_changed_at' => now(), 'tier_locked' => true]);
            }

            return $keyword;
        });

        return new TrackedKeywordResource($keyword->load('latestSnapshot'));
    }
}
