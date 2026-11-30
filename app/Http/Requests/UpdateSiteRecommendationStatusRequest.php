<?php

namespace App\Http\Requests;

use App\Enums\RecommendationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Only the status of a recommendation can be changed by hand; its content belongs to the analysis. */
class UpdateSiteRecommendationStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::enum(RecommendationStatus::class)],
        ];
    }
}
