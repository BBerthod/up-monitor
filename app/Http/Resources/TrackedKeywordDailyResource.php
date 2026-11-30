<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrackedKeywordDailyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'day' => $this->day->toDateString(),
            'clicks' => $this->clicks,
            'impressions' => $this->impressions,
            'ctr' => $this->ctr,
            'position' => $this->position,
            'page' => $this->page,
        ];
    }
}
