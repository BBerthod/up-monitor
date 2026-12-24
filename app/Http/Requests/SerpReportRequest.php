<?php

namespace App\Http\Requests;

class SerpReportRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'days' => ['sometimes', 'integer', 'min:7', 'max:90'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
