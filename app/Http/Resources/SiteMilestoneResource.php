<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteMilestoneResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'site_id' => $this->site_id,
            'is_global' => $this->site_id === null,
            'occurred_on' => $this->occurred_on->toDateString(),
            'ended_on' => $this->ended_on?->toDateString(),
            'category' => $this->category->value,
            'title' => $this->title,
            'detail' => $this->detail,
            'expected_metric' => $this->expected_metric?->value,
            'source' => $this->source,
            'confidence' => $this->confidence?->value,
            'origin' => $this->origin->value,
            'status' => $this->status->value,
            'deploy_event_id' => $this->deploy_event_id,
            'import_key' => $this->import_key,
            'impact' => $this->impact_computed_at === null ? null : [
                'metric' => $this->impact_metric,
                'before' => $this->impact_before,
                'after' => $this->impact_after,
                'delta_pct' => $this->impact_delta_pct,
                'verdict' => $this->impact_verdict?->value,
                'computed_at' => $this->impact_computed_at->toIso8601String(),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
