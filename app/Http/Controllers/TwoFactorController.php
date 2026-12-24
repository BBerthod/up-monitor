<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Turns the second factor of the current user on and off, from their profile. */
class TwoFactorController extends Controller
{
    /** Opened by the password; the secret is readable on screen only while it lasts. */
    private const SETUP_SESSION_KEY = 'two_factor_setup';

    private const SETUP_LIFETIME_MINUTES = 10;

    private const RECOVERY_CODES_FLASH_KEY = 'two_factor_recovery_codes';

    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
        ]);

        $user = $request->user();

        if (! $this->twoFactor->prepare($user)) {
            return redirect()->route('profile.edit')->with('error', 'Two-factor authentication is already on.');
        }

        $request->session()->put(self::SETUP_SESSION_KEY, [
            'expires_at' => now()->addMinutes(self::SETUP_LIFETIME_MINUTES)->getTimestamp(),
            'replaces' => Auth::hashPasswordForCookie($user->password),
            // The same password under a new hash. Saved on activation, it ends every session and
            // "remember me" cookie opened with the password alone (AuthenticateSession compares hashes).
            'password' => Crypt::encryptString(Hash::make($validated['current_password'])),
        ]);

        return redirect()->route('profile.two-factor.show');
    }

    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->setup($request) === null) {
            return redirect()->route('profile.edit');
        }

        return Inertia::render('Profile/TwoFactorSetup', $this->twoFactor->enrolment($request->user()));
    }

    public function confirm(Request $request): RedirectResponse
    {
        $setup = $this->setup($request);

        if ($setup === null) {
            return redirect()->route('profile.edit')->with('error', 'The setup has expired. Enter your password to start again.');
        }

        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();
        $recoveryCodes = $this->twoFactor->confirm($user, $validated['code'], (string) $request->ip());

        if ($recoveryCodes === null) {
            throw ValidationException::withMessages([
                'code' => 'This code is not valid. Check the clock of your phone, then enter the code it shows now.',
            ]);
        }

        $this->endOtherSessions($request, $user, Crypt::decryptString($setup['password']));
        $request->session()->forget(self::SETUP_SESSION_KEY);

        // Locks the setup page, secret included, that the back button could bring back.
        Inertia::clearHistory();

        return $this->revealRecoveryCodes($recoveryCodes)->with('success', 'Two-factor authentication is on.');
    }

    public function recoveryCodes(Request $request): Response|RedirectResponse
    {
        $encrypted = $request->session()->get(self::RECOVERY_CODES_FLASH_KEY);

        if ($encrypted === null) {
            return redirect()->route('profile.edit');
        }

        return Inertia::render('Profile/RecoveryCodes', ['codes' => Crypt::decrypt($encrypted)]);
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password']]);

        $recoveryCodes = $this->twoFactor->regenerateRecoveryCodes($request->user());

        return $recoveryCodes === null
            ? redirect()->route('profile.edit')
            : $this->revealRecoveryCodes($recoveryCodes)->with('success', 'Your previous recovery codes no longer work.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'code' => ['required', 'string', 'max:50'],
        ]);

        $user = $request->user();

        if (! $this->twoFactor->verify($user, $validated['code'], (string) $request->ip())) {
            throw ValidationException::withMessages(['code' => 'This code is not valid or has already been used.']);
        }

        $this->twoFactor->disable($user);

        return redirect()->route('profile.edit')->with('success', 'Two-factor authentication is off.');
    }

    /** @return array{expires_at: int, replaces: string, password: string}|null */
    private function setup(Request $request): ?array
    {
        $setup = $request->session()->get(self::SETUP_SESSION_KEY);
        $user = $request->user();

        if ($setup === null
            || $setup['expires_at'] <= now()->getTimestamp()
            || ! hash_equals($setup['replaces'], Auth::hashPasswordForCookie($user->password))
            || $user->twoFactor === null
            || $user->hasTwoFactorEnabled()) {
            $request->session()->forget(self::SETUP_SESSION_KEY);

            return null;
        }

        return $setup;
    }

    private function endOtherSessions(Request $request, User $user, string $passwordHash): void
    {
        $user->forceFill(['password' => $passwordHash])->setRememberToken(Str::random(60));
        $user->save();

        // This browser stays signed in, and remembered if it was.
        Auth::login($user, $request->cookies->has(Auth::getRecallerName()));
    }

    /**
     * Encrypted: the session store never holds the codes in clear.
     *
     * @param  list<string>  $recoveryCodes
     */
    private function revealRecoveryCodes(array $recoveryCodes): RedirectResponse
    {
        return redirect()->route('profile.two-factor.recovery-codes')
            ->with(self::RECOVERY_CODES_FLASH_KEY, Crypt::encrypt($recoveryCodes));
    }
}
