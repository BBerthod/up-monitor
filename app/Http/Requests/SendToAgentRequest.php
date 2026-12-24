<?php

namespace App\Http\Requests;

use App\Services\Tascinx\TascinxAgentDispatcher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Send to Claude / Codex" on an insight or a recommendation: the agent is the only input. */
class SendToAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'agent' => ['required', 'string', Rule::in(TascinxAgentDispatcher::AGENTS)],
        ];
    }
}
