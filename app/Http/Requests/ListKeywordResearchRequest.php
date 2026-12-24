<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Reads stored researches of the caller's team; never calls DataForSEO. */
class ListKeywordResearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->team_id !== null && $user->tokenCan('seo:read');
    }

    public function rules(): array
    {
        return [
            'site_id' => ['sometimes', 'integer', Rule::exists('sites', 'id')->where('team_id', $this->user()?->team_id)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
