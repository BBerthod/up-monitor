<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $twoFactor = $request->user()->hasTwoFactorEnabled() ? $request->user()->twoFactor : null;

        return Inertia::render('Profile/Edit', [
            'twoFactor' => $twoFactor === null ? null : [
                'enabledAt' => $twoFactor->confirmed_at->toIso8601String(),
                'recoveryCodesLeft' => count($twoFactor->recovery_codes ?? []),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $changesEmail = $request->input('email') !== $request->user()->email;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email,'.$request->user()->id],
            // The email receives the password reset links: whoever changes it owns the account.
            'current_password' => Rule::when($changesEmail, ['required', 'string', 'current_password'], ['exclude']),
        ]);

        $request->user()->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ]);

        return back()->with('success', 'Profile updated successfully.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
            'revoke_tokens' => ['sometimes', 'boolean'],
        ]);

        if (! Hash::check($validated['current_password'], $request->user()->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        if ($request->boolean('revoke_tokens')) {
            $request->user()->tokens()->delete();
        }

        return back()->with('success', 'Password updated successfully.');
    }
}
