<?php

namespace App\Http\Requests;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Services\SiteRecommendationService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BatchSiteRecommendationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'run_id' => ['required', 'string', 'max:64'],
            'seen_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'recommendations' => ['required', 'array', 'min:1', 'max:100'],
            'recommendations.*' => ['array'],
            'recommendations.*.kind' => ['required', 'string', Rule::enum(RecommendationKind::class)],
            'recommendations.*.title' => [
                'required', 'string', 'max:255',
                // A title with no letter or digit has an empty key and could never be matched again.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && SiteRecommendationService::normalizeTitle($value) === '') {
                        $fail('The title must contain at least one letter or digit.');
                    }
                },
            ],
            'recommendations.*.facet' => ['nullable', 'string', 'max:40'],
            'recommendations.*.detail' => ['nullable', 'string', 'max:20000'],
            'recommendations.*.evidence' => ['nullable', 'string', 'max:20000'],
            'recommendations.*.impact' => ['nullable', 'string', Rule::enum(RecommendationLevel::class)],
            'recommendations.*.effort' => ['nullable', 'string', Rule::enum(RecommendationLevel::class)],
        ];
    }
}
