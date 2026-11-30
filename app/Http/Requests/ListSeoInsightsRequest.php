<?php

namespace App\Http\Requests;

class ListSeoInsightsRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'include_acknowledged' => ['sometimes', 'boolean'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
