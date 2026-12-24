<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesServerThresholds;
use App\Models\Server;
use Illuminate\Foundation\Http\FormRequest;

class StoreServerRequest extends FormRequest
{
    use ValidatesServerThresholds;

    public function authorize(): bool
    {
        return $this->user()->can('create', Server::class);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'dokploy_server_id' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            ...$this->thresholdRules(),
        ];
    }
}
