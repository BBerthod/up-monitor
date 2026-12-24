<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PendingTwoFactorLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request, PendingTwoFactorLogin $pendingLogin): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');
        $protected = null;

        // The callback runs once the password is right, and keeps a protected account logged out.
        $loggedIn = Auth::attemptWhen($credentials, function (User $user) use (&$protected): bool {
            $protected = $user->hasTwoFactorEnabled() ? $user : null;

            return $protected === null;
        }, $remember);

        if ($protected !== null) {
            $pendingLogin->start($request->session(), $protected, $remember);

            return redirect()->route('two-factor.challenge');
        }

        if (! $loggedIn) {
            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Locks the encrypted pages (two-factor secret, recovery codes) the back button could bring back.
        Inertia::clearHistory();

        return redirect()->route('login');
    }
}
