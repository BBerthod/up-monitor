<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListMonitorReportsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'site' => ['nullable', 'integer'],
            'since' => ['nullable', 'date'],
        ];
    }
}
