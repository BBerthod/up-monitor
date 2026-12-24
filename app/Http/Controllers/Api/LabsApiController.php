<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListLabsSnapshotRequest;
use App\Models\LabsCompetitor;
use App\Models\LabsRankedKeyword;
use App\Models\LabsSnapshot;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/** Read-only: serves the last stored Labs snapshot, never calls DataForSEO. */
class LabsApiController extends Controller
{
    public function rankedKeywords(ListLabsSnapshotRequest $request, Site $site): JsonResponse
    {
        $snapshot = $this->latest($site, LabsSnapshot::KIND_RANKED_KEYWORDS);
        // tracked_keywords is unique on (site_id, market, keyword): at most one match per row.
        $rows = LabsRankedKeyword::query()->where('labs_snapshot_id', $snapshot->id)
            ->leftJoin('tracked_keywords', function ($join) use ($site, $snapshot): void {
                $join->on('tracked_keywords.keyword', '=', 'labs_ranked_keywords.keyword')
                    ->where('tracked_keywords.site_id', $site->id)->where('tracked_keywords.market', $snapshot->market);
            })
            ->select('labs_ranked_keywords.*', 'tracked_keywords.id AS tracked_keyword_id')
            ->orderByRaw('labs_ranked_keywords.etv IS NULL')->orderByDesc('labs_ranked_keywords.etv')
            ->orderByRaw('labs_ranked_keywords.search_volume IS NULL')->orderByDesc('labs_ranked_keywords.search_volume')
            ->orderBy('labs_ranked_keywords.keyword')->orderBy('labs_ranked_keywords.id')
            ->paginate($request->integer('per_page', 100))->withQueryString()
            ->through(fn (LabsRankedKeyword $row): array => [
                'keyword' => $row->keyword,
                'search_volume' => $row->search_volume,
                'keyword_difficulty' => $row->keyword_difficulty,
                'cpc' => $row->cpc,
                'serp_type' => $row->serp_type,
                'position' => $row->position,
                'rank_absolute' => $row->rank_absolute,
                'url' => $row->url,
                'etv' => $row->etv,
                'tracked_keyword_id' => $row->tracked_keyword_id === null ? null : (int) $row->tracked_keyword_id,
            ]);

        return JsonResource::collection($rows)->additional(['snapshot' => $this->describe($snapshot)])->response();
    }

    public function competitors(ListLabsSnapshotRequest $request, Site $site): JsonResponse
    {
        $snapshot = $this->latest($site, LabsSnapshot::KIND_COMPETITORS);
        $rows = LabsCompetitor::query()->where('labs_snapshot_id', $snapshot->id)
            ->orderByRaw('intersections IS NULL')->orderByDesc('intersections')->orderBy('domain')->orderBy('id')
            ->paginate($request->integer('per_page', 100))->withQueryString()
            ->through(fn (LabsCompetitor $row): array => [
                'domain' => $row->domain,
                'avg_position' => $row->avg_position,
                'intersections' => $row->intersections,
                'organic_etv' => $row->organic_etv,
                'organic_count' => $row->organic_count,
            ]);

        return JsonResource::collection($rows)->additional(['snapshot' => $this->describe($snapshot)])->response();
    }

    private function latest(Site $site, string $kind): LabsSnapshot
    {
        $snapshot = LabsSnapshot::query()->with('spend')->where('site_id', $site->id)->where('kind', $kind)
            ->orderByDesc('fetched_at')->orderByDesc('id')->first();
        abort_if($snapshot === null, 404, 'No Labs snapshot for this site yet.');

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function describe(LabsSnapshot $snapshot): array
    {
        return [
            'fetched_at' => $snapshot->fetched_at->toIso8601String(),
            'market' => $snapshot->market,
            'location_code' => $snapshot->location_code,
            'language_code' => $snapshot->language_code,
            'target' => $snapshot->target,
            'total_count' => $snapshot->total_count,
            'items_count' => $snapshot->items_count,
            'cost_usd' => $snapshot->spend?->cost_usd,
        ];
    }
}
