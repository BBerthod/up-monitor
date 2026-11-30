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
            // Results read: a null position means "beyond this depth", not "unranked".
            'depth' => $this->depth,
            'position' => $this->position,
            'our_url' => $this->our_url,
            'target_matched' => $this->target_matched,
            'features' => $this->features,
            'has_ai_overview' => $this->has_ai_overview,
            'ai_overview_cites_us' => $this->ai_overview_cites_us,
            'local_pack_position' => $this->local_pack_position,
            'knowledge_panel_ours' => $this->knowledge_panel_ours,
            'results' => SerpResultResource::collection($this->whenLoaded('results')),
        ];
    }
}
