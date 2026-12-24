<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ListTrackedKeywordsRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'market' => ['sometimes', 'string', Rule::in(array_keys(config('monitoring.keyword_serp.markets', [])))],
            'tier' => ['sometimes', 'string', Rule::in(['daily', 'weekly', 'monthly', 'paused'])],
            'active' => ['sometimes', 'boolean'],
            'is_target' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ];
    }
}
