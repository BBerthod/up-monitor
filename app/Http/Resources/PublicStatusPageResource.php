<?php

namespace App\Http\Resources;

use App\Services\PublicStatusPageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What an unauthenticated visitor may see of a status page: no monitor URL,
 * keyword, request headers or notification channels — those belong to the team.
 */
class PublicStatusPageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'theme' => $this->theme,
            'monitors' => $this->monitors->map(fn ($monitor) => [
                'id' => $monitor->id,
                'name' => PublicStatusPageService::publicName($monitor->name),
            ])->values(),
        ];
    }
}
