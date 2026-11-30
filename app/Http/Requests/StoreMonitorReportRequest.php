<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreMonitorReportRequest extends FormRequest
{
    private const MAX_BODY_BYTES = 262144;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'run_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+\z/'],
            'run_at' => ['required', 'date', 'after:2020-01-01', 'before_or_equal:'.now()->addDay()->toDateTimeString()],
            'scope' => ['required', 'string', 'max:190'],
            'organization' => ['nullable', 'string', 'max:190'],
            'verdict' => ['nullable', 'string', 'max:32'],
            'counts' => ['nullable', 'array'],
            'counts.crit' => ['nullable', 'integer', 'min:0'],
            'counts.high' => ['nullable', 'integer', 'min:0'],
            'counts.warn' => ['nullable', 'integer', 'min:0'],
            'counts.info' => ['nullable', 'integer', 'min:0'],
            'artifact_url' => ['nullable', 'string', 'url:https', 'max:2048'],
            'todo' => ['nullable', 'array', 'max:200'],
            'todo.*.site' => ['required', 'string', 'max:190'],
            'todo.*.severity' => ['required', Rule::in(['CRIT', 'HIGH'])],
            'todo.*.code' => ['nullable', 'string', 'max:100'],
            'todo.*.title' => ['required', 'string', 'max:500'],
            'todo.*.status' => ['nullable', 'string', 'max:32'],
            'sites' => ['nullable', 'array', 'max:200'],
            'sites.*.alias' => ['required', 'string', 'max:190'],
            'sites.*.status' => ['required', 'string', 'max:32'],
            'sites.*.counts' => ['nullable', 'array'],
            'sites.*.counts.crit' => ['nullable', 'integer', 'min:0'],
            'sites.*.counts.high' => ['nullable', 'integer', 'min:0'],
            'sites.*.counts.warn' => ['nullable', 'integer', 'min:0'],
            'sites.*.counts.info' => ['nullable', 'integer', 'min:0'],
            'sites.*.metrics' => ['nullable', 'array', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $name => $metric) {
                    if (! preg_match('/^[a-z0-9_]{1,64}\z/', (string) $name)) {
                        $fail("The {$attribute} keys must match [a-z0-9_] and be at most 64 characters.");

                        return;
                    }

                    if ($metric !== null && ! is_scalar($metric)) {
                        $fail("The {$attribute} values must be scalar or null.");

                        return;
                    }

                    if (is_string($metric) && mb_strlen($metric) > 255) {
                        $fail("The {$attribute} string values may not exceed 255 characters.");

                        return;
                    }
                }
            }],
        ];
    }

    /**
     * The whole validated body is stored as jsonb: cap it.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (strlen((string) json_encode($validator->validated())) > self::MAX_BODY_BYTES) {
                    $validator->errors()->add('body', 'The report is too large: the validated body may not exceed 256 KB.');
                }
            },
        ];
    }
}
