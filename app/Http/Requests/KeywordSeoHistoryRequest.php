<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class KeywordSeoHistoryRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->fromDate()->gt($this->toDate())) {
                $validator->errors()->add('to', 'The to date must be on or after from.');
            } elseif ($this->fromDate()->diffInDays($this->toDate()) >= 400) {
                $validator->errors()->add('from', 'The window may not exceed 400 days.');
            }
        }];
    }

    public function fromDate(): CarbonImmutable
    {
        return $this->filled('from')
            ? CarbonImmutable::parse($this->string('from')->toString())->startOfDay()
            : $this->toDate()->subDays(89);
    }

    public function toDate(): CarbonImmutable
    {
        return $this->filled('to')
            ? CarbonImmutable::parse($this->string('to')->toString())->startOfDay()
            : CarbonImmutable::today();
    }
}
