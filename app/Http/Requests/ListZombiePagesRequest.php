<?php

namespace App\Http\Requests;

class ListZombiePagesRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ];
    }
}
