<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesServerThresholds;
use Illuminate\Foundation\Http\FormRequest;

class UpdateServerRequest extends FormRequest
{
    use ValidatesServerThresholds;

    public function authorize(): bool
    {
        $server = $this->route('server');

        if (! $this->user() || ! $server instanceof \App\Models\Server) {
            return false;
        }

        return $this->user()->can('update', $server);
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
