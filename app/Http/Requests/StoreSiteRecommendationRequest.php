<?php

namespace App\Http\Requests;

class StoreSiteRecommendationRequest extends BatchSiteRecommendationsRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $single = ['run_id' => ['nullable', 'string', 'max:64'], 'seen_on' => $rules['seen_on']];
        foreach ($rules as $key => $rule) {
            if (str_starts_with($key, 'recommendations.*.')) {
                $single[substr($key, strlen('recommendations.*.'))] = $rule;
            }
        }

        return $single;
    }
}
