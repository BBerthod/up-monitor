<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportTrackedKeywordsRequest;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Keywords\MarketResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrackedKeywordImportController extends Controller
{
    public function __invoke(ImportTrackedKeywordsRequest $request, MarketResolver $markets): JsonResponse
    {
        $site = $request->trackedSite();
        $data = $request->validated();

        $counts = DB::transaction(function () use ($site, $data, $markets): array {
            Site::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();
            $created = 0;
            $updated = 0;
            // Lowest id first: it is the one kept when legacy duplicates already exist.
            $known = [];

            foreach ($site->trackedKeywords()->orderBy('id')->get() as $existing) {
                $known[$existing->market.'|'.TrackedKeyword::matchKey($existing->keyword)] ??= $existing;
            }

            // Active-keyword cap, checked under the site lock; paused keywords hold no slot, new and reactivated keywords take one.
            $activating = [];
            foreach ($data['keywords'] as $entry) {
                $key = $entry['market'].'|'.TrackedKeyword::matchKey($entry['keyword']);
                if (! isset($known[$key]) || (! $known[$key]->active && $known[$key]->tier !== 'paused')) {
                    $activating[$key] = true;
                }
            }
            $cap = (int) config('monitoring.keyword_serp.weekly_cap_per_site', 100);
            $left = max(0, $cap - $site->trackedKeywords()->where('active', true)->where('tier', '!=', 'paused')->count());
            if (count($activating) > $left) {
                throw ValidationException::withMessages(['keywords' => sprintf(
                    'A site can have at most %d active keywords: this import needs %d more, %d left.', $cap, count($activating), $left,
                )]);
            }

            foreach ($data['keywords'] as $entry) {
                $key = $entry['market'].'|'.TrackedKeyword::matchKey($entry['keyword']);
                $keyword = $known[$key] ?? new TrackedKeyword([
                    'site_id' => $site->id,
                    'market' => $entry['market'],
                    'keyword' => TrackedKeyword::normalize($entry['keyword']),
                ]);
                $isNew = ! $keyword->exists;

                // Only a new keyword takes the import's source: an existing one keeps its provenance (gsc, seedr, manual).
                if ($isNew) {
                    $keyword->fill($markets->attributes($entry['market']) + ['tier' => 'weekly', 'source' => $data['source']]);
                }

                // Importing a keyword again is a request to track it: an inactive one comes back and is checked at the next dispatch.
                if (! $isNew && ! $keyword->active) {
                    $keyword->active = true;
                    $keyword->next_check_at = null;
                }

                foreach (['target_url', 'is_target'] as $attribute) {
                    if (array_key_exists($attribute, $entry)) {
                        $keyword->setAttribute($attribute, $entry[$attribute]);
                    }
                }

                $keyword->save();
                $known[$key] = $keyword;
                if ($isNew) {
                    $created++;
                } else {
                    $updated++;
                }
            }

            return ['created' => $created, 'updated' => $updated, 'total' => count($data['keywords'])];
        });

        return response()->json($counts);
    }
}
