<?php

namespace App\Http\Requests;

use App\Enums\HeartbeatKind;
use App\Models\Heartbeat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreHeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Heartbeat::class);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(HeartbeatKind::class)],
            'expected_period_minutes' => ['required', 'integer', 'min:1', 'max:525600'],
            'grace_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
            // A site of another team must be refused, not silently attached.
            'site_id' => [
                'nullable',
                'integer',
                Rule::exists('sites', 'id')->where('team_id', $this->user()->team_id),
            ],
            'is_active' => ['boolean'],
        ];
    }
}
