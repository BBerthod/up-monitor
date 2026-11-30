<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class ListSearchEngineUpdatesRequest extends ReadKeywordSeoRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->tokenCan('seo:read');
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($this->fromDate()->gt($this->toDate())) {
                $validator->errors()->add('to', 'The end must be on or after the start.');
            }
            if ($this->fromDate()->lt($this->toDate()->subYears(3)->addDay())) {
                $validator->errors()->add('from', 'The window may not exceed three years.');
            }
        }];
    }

    public function fromDate(): CarbonImmutable
    {
        return $this->filled('from')
            ? CarbonImmutable::parse($this->string('from')->toString())->startOfDay()
            : $this->toDate()->subDays(364);
    }

    public function toDate(): CarbonImmutable
    {
        return $this->filled('to')
            ? CarbonImmutable::parse($this->string('to')->toString())->startOfDay()
            : CarbonImmutable::today();
    }
}
