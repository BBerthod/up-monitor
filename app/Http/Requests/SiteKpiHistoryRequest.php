<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SiteKpiHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'days' => ['nullable', 'integer', 'min:1', 'max:400'],
            'metrics' => ['bail', 'nullable', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail): void {
                $keys = explode(',', (string) $value);

                if (count($keys) > 30) {
                    $fail('The metrics list may not contain more than 30 keys.');

                    return;
                }

                foreach ($keys as $key) {
                    if (! preg_match('/^[a-z0-9_]+\.[a-z0-9_]+\z/', $key)) {
                        $fail('Each metrics key must look like source.metric (lowercase letters, digits, underscores).');

                        return;
                    }
                }
            }],
        ];
    }

    /**
     * @return list<string>|null
     */
    public function metricKeys(): ?array
    {
        $metrics = $this->input('metrics');

        return is_string($metrics) && $metrics !== '' ? explode(',', $metrics) : null;
    }
}
