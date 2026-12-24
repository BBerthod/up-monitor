<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReadKeywordSeoRequest;
use App\Http\Requests\UpdateSiteSeoBriefRequest;
use App\Http\Resources\SiteMilestoneResource;
use App\Models\Site;
use App\Models\SiteSeoBrief;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SiteSeoBriefApiController extends Controller
{
    public function show(ReadKeywordSeoRequest $request, Site $site): JsonResponse
    {
        $brief = $site->seoBrief()->first();
        $data = $this->fields($brief);
        $data['recent_milestones'] = SiteMilestoneResource::collection(
            $site->milestones()->orderByDesc('occurred_on')->orderByDesc('id')->limit(20)->get(),
        )->resolve($request);

        return response()->json(['data' => $data]);
    }

    public function update(UpdateSiteSeoBriefRequest $request): JsonResponse
    {
        $site = $request->briefSite();
        $brief = DB::transaction(function () use ($site, $request): SiteSeoBrief {
            Site::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();

            // Omitted fields keep their previous value; explicit null clears them.
            return $site->seoBrief()->updateOrCreate([], $request->validated() + ['updated_by' => $request->user()->id]);
        });

        return response()->json(['data' => $this->fields($brief->fresh())]);
    }

    private function fields(?SiteSeoBrief $brief): array
    {
        $fields = ['id', 'site_id', 'audience', 'money_pages', 'focus_topics', 'known_competitors', 'notes_markdown', 'business_name', 'brand_terms', 'keyword_seeding', 'updated_by', 'created_at', 'updated_at'];
        $data = [];
        foreach ($fields as $field) {
            $data[$field] = $brief?->getAttribute($field);
        }
        // Without a brief, seeding keeps its default.
        $data['keyword_seeding'] ??= true;

        return $data;
    }
}
