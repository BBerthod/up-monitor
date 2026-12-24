<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteRecommendationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'site_id' => $this->site_id,
            // Callers load the site (or set the relation) so a list costs no extra query.
            'site_alias' => $this->relationLoaded('site') ? ($this->site?->alias ?: $this->site?->primary_domain) : null,
            'kind' => $this->kind->value,
            'facet' => $this->facet,
            'title' => $this->title,
            'detail' => $this->detail,
            'evidence' => $this->evidence,
            'impact' => $this->impact?->value,
            'effort' => $this->effort?->value,
            'status' => $this->status->value,
            'status_changed_at' => $this->status_changed_at?->toIso8601String(),
            'first_seen_on' => $this->first_seen_on->toDateString(),
            'last_seen_on' => $this->last_seen_on->toDateString(),
            'source_run_id' => $this->source_run_id,
            'vikunja_task_id' => $this->vikunja_task_id,
            'tascinx_item_id' => $this->tascinx_item_id,
            'card' => $this->card(),
            // Up builds no link to a card anywhere, so there is none to show yet.
            'kanban_url' => null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The card the recommendation is on, whichever board holds it, or null.
     * The url is null: like the insight cards, Up builds no link to a board item.
     *
     * @return array{provider: 'tascinx'|'vikunja', id: string|int, url: null}|null
     */
    private function card(): ?array
    {
        if ($this->tascinx_item_id !== null) {
            return ['provider' => 'tascinx', 'id' => $this->tascinx_item_id, 'url' => null];
        }

        if ($this->vikunja_task_id !== null) {
            return ['provider' => 'vikunja', 'id' => $this->vikunja_task_id, 'url' => null];
        }

        return null;
    }
}
