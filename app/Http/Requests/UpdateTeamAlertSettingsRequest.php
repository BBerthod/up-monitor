<?php

namespace App\Http\Requests;

use App\Services\TeamSettings;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTeamAlertSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->team_id !== null;
    }

    /**
     * Only the keys declared in TeamSettings are validated, and validated() returns
     * nothing else: secrets such as the Vikunja token cannot be written through here.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return app(TeamSettings::class)->rules();
    }
}
