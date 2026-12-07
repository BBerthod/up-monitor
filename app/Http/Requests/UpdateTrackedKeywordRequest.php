<?php

namespace App\Http\Requests;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTrackedKeywordRequest extends FormRequest
{
    public function trackedSite(): Site
    {
        // Resolve before the policy check so a foreign team's site returns 403.
        return Site::withoutGlobalScope('team')->findOrFail((string) $this->route('site'));
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->tokenCan('keywords:write') && $user->can('update', $this->trackedSite());
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'tier' => ['required', 'string', Rule::in(['daily', 'weekly', 'monthly', 'paused'])],
        ];
    }
}
