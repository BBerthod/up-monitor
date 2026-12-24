<?php

namespace App\Http\Requests;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneConfidence;
use App\Enums\MilestoneMetric;
use App\Enums\MilestoneStatus;
use App\Models\SiteMilestone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSiteMilestoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'occurred_on' => ['sometimes', 'date_format:Y-m-d'],
            'ended_on' => ['nullable', 'date_format:Y-m-d'],
            'category' => ['sometimes', 'string', Rule::enum(MilestoneCategory::class)],
            'title' => ['sometimes', 'string', 'max:255'],
            'detail' => ['nullable', 'string', 'max:20000'],
            'expected_metric' => ['nullable', 'string', Rule::enum(MilestoneMetric::class)],
            'source' => ['nullable', 'string', 'max:255'],
            'confidence' => ['nullable', 'string', Rule::enum(MilestoneConfidence::class)],
            'status' => ['sometimes', 'string', Rule::enum(MilestoneStatus::class)],
        ];
    }

    /** ended_on is compared with the occurred_on the row will have, sent or stored. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['occurred_on', 'ended_on'])) {
                return;
            }

            /** @var SiteMilestone|null $milestone */
            $milestone = $this->route('milestone');
            $occurredOn = $this->input('occurred_on', $milestone?->occurred_on?->toDateString());
            $endedOn = $this->exists('ended_on') ? $this->input('ended_on') : $milestone?->ended_on?->toDateString();

            if ($occurredOn !== null && $endedOn !== null && $endedOn < $occurredOn) {
                $validator->errors()->add('ended_on', 'The ended on field must be a date after or equal to occurred on.');
            }
        }];
    }
}
