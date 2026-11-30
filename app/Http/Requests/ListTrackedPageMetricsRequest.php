<?php

namespace App\Http\Requests;

class ListTrackedPageMetricsRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'url' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'latest' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
