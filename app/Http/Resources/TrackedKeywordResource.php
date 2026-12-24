<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrackedKeywordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'keyword' => $this->keyword,
            'market' => $this->market,
            'source' => $this->source,
            'tier' => $this->tier,
            'active' => $this->active,
            'is_target' => $this->is_target,
            'target_url' => $this->target_url,
            'monthly_revenue' => $this->monthly_revenue,
            'gsc_impressions_28d' => $this->gsc_impressions_28d,
            'search_volume' => $this->search_volume,
            'keyword_difficulty' => $this->keyword_difficulty,
            'metrics_checked_at' => $this->metrics_checked_at?->toIso8601String(),
            'last_position' => $this->last_position,
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'last_seen_top20_at' => $this->last_seen_top20_at?->toIso8601String(),
            'next_check_at' => $this->next_check_at?->toIso8601String(),
            'local_pack_position' => $this->relationLoaded('latestSnapshot') ? $this->latestSnapshot?->local_pack_position : null,
            'knowledge_panel_ours' => $this->relationLoaded('latestSnapshot') ? $this->latestSnapshot?->knowledge_panel_ours : null,
            'latest_serp' => SerpSnapshotResource::make($this->whenLoaded('latestSnapshot')),
        ];
    }
}
