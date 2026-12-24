<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class ListPageRevenueRequest extends ReadKeywordSeoRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
            // Former name of per_page, still accepted.
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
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
            if ($this->fromDate()->diffInDays($this->toDate()) >= 400) {
                $validator->errors()->add('from', 'The window may not exceed 400 days.');
            }
        }];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', $this->integer('limit', 100));
    }

    public function fromDate(): CarbonImmutable
    {
        return $this->filled('from')
            ? CarbonImmutable::parse($this->string('from')->toString())->startOfDay()
            : $this->toDate()->subDays(29);
    }

    public function toDate(): CarbonImmutable
    {
        return $this->filled('to')
            ? CarbonImmutable::parse($this->string('to')->toString())->startOfDay()
            : CarbonImmutable::today();
    }
}
