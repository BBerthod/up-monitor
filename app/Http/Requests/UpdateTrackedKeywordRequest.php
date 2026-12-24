<?php

namespace App\Http\Requests;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTrackedKeywordRequest extends FormRequest
{
    public function trackedSite(): Site
    {
        // Resolve before the policy check so a foreign team's site returns 403.
        return Site::withoutGlobalScope('team')->findOrFail((string) $this->route('site'));
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->tokenCan('keywords:write') && $user->can('update', $this->trackedSite());
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'tier' => ['required', 'string', Rule::in(['daily', 'weekly', 'monthly', 'paused'])],
        ];
    }

    /** Refuse any field other than tier instead of dropping it silently. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['tier']) as $field) {
                $validator->errors()->add($field, sprintf(
                    'The %s field cannot be changed here: this endpoint only accepts tier. Set is_target and target_url with POST /sites/{site}/tracked-keywords/import.',
                    $field,
                ));
            }
        });
    }
}
