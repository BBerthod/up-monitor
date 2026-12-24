<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $target = $this->route('user');

        if (! $actor->isAdmin()) {
            return false;
        }

        // An admin only manages their own team; only a super admin crosses teams.
        if (! $actor->isSuperAdmin() && $target->team_id !== $actor->team_id) {
            return false;
        }

        // Cannot edit a user of equal or higher level (unless it's yourself)
        if ($target->id !== $actor->id && $target->role->level() >= $actor->role->level()) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        $userId = $this->route('user')->id;

        $assignable = array_map(
            fn (UserRole $r) => $r->value,
            $this->user()->role->assignableRoles(),
        );

        // The email receives the password reset links: changing either one takes the account over.
        $changesOwnCredentials = $userId === $this->user()->id
            && ($this->input('email') !== $this->user()->email || $this->filled('password'));

        return [
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($userId)],
            'password' => 'nullable|string|confirmed|min:8',
            'current_password' => Rule::when($changesOwnCredentials, ['required', 'string', 'current_password'], ['exclude']),
            'role' => ['nullable', 'string', Rule::in($assignable)],
        ];
    }
}
