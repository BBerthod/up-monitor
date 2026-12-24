<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** May pay for up to two SERP checks: seo:write, like the other SEO calls that write. */
class SerpOverlapRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->team_id !== null && $user->tokenCan('seo:write');
    }

    public function rules(): array
    {
        return [
            'query_a' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'query_b' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'market' => ['required', 'string', Rule::in(array_keys((array) config('monitoring.keyword_serp.markets', [])))],
        ];
    }
}
