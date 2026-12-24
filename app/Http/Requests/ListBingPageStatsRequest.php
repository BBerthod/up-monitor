<?php

namespace App\Http\Requests;

class ListBingPageStatsRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'page_url' => ['sometimes', 'string', 'max:2048'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ];
    }
}
