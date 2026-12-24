<?php

namespace App\Http\Requests;

class SerpHealthRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'min_impressions' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
