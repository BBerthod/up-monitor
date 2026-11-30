<?php

namespace App\Http\Requests;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneConfidence;
use App\Enums\MilestoneMetric;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSiteMilestoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return self::milestoneRules();
    }

    /**
     * Rules of one milestone, shared with the batch request: $prefix is the path
     * of the milestone in the payload ("" or "milestones.*.").
     *
     * @return array<string, array<int, mixed>>
     */
    public static function milestoneRules(string $prefix = ''): array
    {
        return [
            $prefix.'global' => ['sometimes', 'boolean'],
            $prefix.'occurred_on' => ['required', 'date_format:Y-m-d'],
            $prefix.'ended_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'occurred_on'],
            $prefix.'category' => ['required', 'string', Rule::enum(MilestoneCategory::class)],
            $prefix.'title' => ['required', 'string', 'max:255'],
            $prefix.'detail' => ['nullable', 'string', 'max:20000'],
            $prefix.'expected_metric' => ['nullable', 'string', Rule::enum(MilestoneMetric::class)],
            $prefix.'source' => ['nullable', 'string', 'max:255'],
            $prefix.'confidence' => ['nullable', 'string', Rule::enum(MilestoneConfidence::class)],
            $prefix.'origin' => ['sometimes', 'string', Rule::enum(MilestoneOrigin::class)],
            $prefix.'status' => ['sometimes', 'string', Rule::enum(MilestoneStatus::class)],
        ];
    }
}
