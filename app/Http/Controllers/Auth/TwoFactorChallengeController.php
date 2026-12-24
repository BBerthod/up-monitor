<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PendingTwoFactorLogin;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Second step of the login of a protected account: the code, after the password. */
class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly PendingTwoFactorLogin $pendingLogin,
        private readonly TwoFactorService $twoFactor,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        return $this->pendingLogin->user($request->session()) === null
            ? $this->startOver()
            // Set when the password has just been reset.
            : Inertia::render('Auth/TwoFactorChallenge', ['status' => session('status')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingLogin->user($request->session());

        if ($user === null) {
            return $this->startOver();
        }

        $validated = $request->validate(['code' => ['required', 'string', 'max:50']]);

        if (! $this->twoFactor->verify($user, $validated['code'], (string) $request->ip())) {
            throw ValidationException::withMessages(['code' => 'This code is not valid or has already been used.']);
        }

        $this->pendingLogin->complete($request->session(), $user);

        return redirect()->intended(route('dashboard'));
    }

    private function startOver(): RedirectResponse
    {
        return redirect()->route('login')->with('error', 'Your sign-in has expired. Enter your password again.');
    }
}
