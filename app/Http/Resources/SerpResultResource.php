<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SerpResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'rank_absolute' => $this->rank_absolute,
            'rank_group' => $this->rank_group,
            'type' => $this->type,
            'domain' => $this->domain,
            'url' => $this->url,
            'title' => $this->title,
            'is_ours' => $this->is_ours,
        ];
    }
}
