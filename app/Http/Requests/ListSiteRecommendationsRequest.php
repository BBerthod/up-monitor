<?php

namespace App\Http\Requests;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSiteRecommendationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::enum(RecommendationStatus::class)],
            'kind' => ['nullable', 'string', Rule::enum(RecommendationKind::class)],
            'site_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }
}
