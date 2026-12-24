<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MonitorReportResource extends JsonResource
{
    /** @var array<string, mixed>|null */
    private ?array $runChanges = null;

    private bool $hasRunChanges = false;

    /**
     * Adds the `changes` key (null when there is no previous run); only the
     * detail endpoint calls it, the list and store responses stay unchanged.
     *
     * @param  array<string, mixed>|null  $changes
     */
    public function withChanges(?array $changes): static
    {
        $this->runChanges = $changes;
        $this->hasRunChanges = true;

        return $this;
    }

    /**
     * The payload is only present when the model was loaded with it: the list
     * endpoint deliberately omits the column to stay light.
     */
    public function toArray(Request $request): array
    {
        $loaded = array_key_exists('payload', $this->resource->getAttributes());

        return [
            'id' => $this->id,
            'run_id' => $this->run_id,
            'run_at' => $this->run_at?->toIso8601String(),
            'scope' => $this->scope,
            'organization' => $this->organization,
            'verdict' => $this->verdict,
            'counts' => $this->counts,
            'artifact_url' => $this->artifact_url,
            'site_aliases' => $this->site_aliases,
            'payload' => $this->when($loaded, fn () => $this->payload),
            'changes' => $this->when($this->hasRunChanges, fn () => $this->runChanges),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
