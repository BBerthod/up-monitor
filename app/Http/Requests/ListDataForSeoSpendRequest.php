<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ListDataForSeoSpendRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->tokenCan('seo:read') && $user->team_id !== null;
    }

    public function rules(): array
    {
        return [
            'month' => ['sometimes', 'date_format:Y-m'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ];
    }

    public function month(): CarbonImmutable
    {
        return $this->filled('month')
            ? CarbonImmutable::createFromFormat('!Y-m', $this->string('month')->toString(), 'UTC')
            : CarbonImmutable::now('UTC')->startOfMonth();
    }
}
