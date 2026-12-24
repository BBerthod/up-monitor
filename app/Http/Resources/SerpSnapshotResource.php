<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SerpSnapshotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'checked_at' => $this->checked_at->toIso8601String(),
            // Null means absent from returned organic items; requested depth is not a coverage guarantee.
            'depth' => $this->depth,
            'provider_metadata' => $this->provider_metadata,
            'position' => $this->position,
            'our_url' => $this->our_url,
            'target_matched' => $this->target_matched,
            'features' => $this->features,
            'has_ai_overview' => $this->has_ai_overview,
            'ai_overview_cites_us' => $this->ai_overview_cites_us,
            'local_pack_position' => $this->local_pack_position,
            'knowledge_panel_ours' => $this->knowledge_panel_ours,
            'results' => SerpResultResource::collection($this->whenLoaded('results')),
            // Block content, with the results only. Null when not stored: checks made before 2026-12-09.
            'ai_overview' => $this->when($this->relationLoaded('results'), fn (): ?array => $this->has_ai_overview
                ? ['references' => $this->serp_details['ai_overview_references'] ?? null] : null),
            'people_also_ask' => $this->when($this->relationLoaded('results'), fn (): ?array => $this->serp_details['people_also_ask'] ?? null),
            'videos' => $this->when($this->relationLoaded('results'), fn (): ?array => $this->serp_details['videos'] ?? null),
            'shopping' => $this->when($this->relationLoaded('results'), fn (): ?array => $this->serp_details['shopping'] ?? null),
        ];
    }
}
