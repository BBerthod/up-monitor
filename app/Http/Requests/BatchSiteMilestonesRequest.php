<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BatchSiteMilestonesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'milestones' => ['required', 'array', 'min:1', 'max:200'],
            'milestones.*' => ['array'],
            'milestones.*.import_key' => ['nullable', 'string', 'max:255'],
            ...StoreSiteMilestoneRequest::milestoneRules('milestones.*.'),
        ];
    }
}
