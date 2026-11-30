<?php

namespace App\Http\Requests;

use App\Enums\SearchEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ListSeoDailyRequest extends FormRequest
{
    /** Widest window a single call may read (days, bounds included). */
    public const MAX_WINDOW_DAYS = 500;

    /** Window read when no bound is given (days, bounds included). */
    public const DEFAULT_WINDOW_DAYS = 90;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'engine' => ['nullable', 'string', Rule::enum(SearchEngine::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->fromDate()->diffInDays($this->toDate()) >= self::MAX_WINDOW_DAYS) {
                    $validator->errors()->add('from', 'The window may not exceed '.self::MAX_WINDOW_DAYS.' days.');
                }
            },
        ];
    }

    public function fromDate(): CarbonImmutable
    {
        return $this->filled('from')
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->string('from')->toString())->startOfDay()
            : $this->toDate()->subDays(self::DEFAULT_WINDOW_DAYS - 1);
    }

    public function toDate(): CarbonImmutable
    {
        return $this->filled('to')
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->string('to')->toString())->startOfDay()
            : CarbonImmutable::today();
    }

    public function engine(): ?SearchEngine
    {
        return SearchEngine::tryFrom($this->string('engine')->toString());
    }
}
