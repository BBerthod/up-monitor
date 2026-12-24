<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PendingTwoFactorLogin;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetController extends Controller
{
    public function showForgotForm(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $credentials = $request->only('email');

        // Runs once the response is sent: neither the answer nor its timing tells whether
        // the account exists. A delivery failure is reported by the deferred callback runner.
        defer(fn () => Password::sendResetLink($credentials));

        return back()->with('status', 'If an account exists for this email address, a password reset link has been sent to it.');
    }

    public function showResetForm(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => $request->string('email')->toString(),
        ]);
    }

    public function reset(Request $request, PendingTwoFactorLogin $pendingLogin): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', 'min:8'],
            'revoke_tokens' => ['sometimes', 'boolean'],
        ]);

        $protected = false;

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, $password) use ($request, $pendingLogin, &$protected): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));

                $user->save();

                if ($request->boolean('revoke_tokens')) {
                    $user->tokens()->delete();
                }

                event(new PasswordReset($user));

                // The link only proves access to the mailbox: a protected account still needs its code.
                if ($protected = $user->hasTwoFactorEnabled()) {
                    $pendingLogin->start($request->session(), $user);
                } else {
                    Auth::login($user);
                }
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route($protected ? 'two-factor.challenge' : 'dashboard')->with('status', __($status));
        }

        // Same message for an unknown email, which would otherwise reveal who has an account.
        throw ValidationException::withMessages([
            'email' => [__(Password::INVALID_TOKEN)],
        ]);
    }
}
