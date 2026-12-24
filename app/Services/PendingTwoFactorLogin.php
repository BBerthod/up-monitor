<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/**
 * A login whose password was right and whose code is still missing. It lives in the
 * session, on the server: the browser never names the account it is logging in to, and
 * stays a guest for every route until the code is accepted.
 */
class PendingTwoFactorLogin
{
    private const SESSION_KEY = 'two_factor_login';

    private const LIFETIME_MINUTES = 10;

    public function start(Session $session, User $user, bool $remember = false): void
    {
        $session->regenerate();
        $session->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'password' => Auth::hashPasswordForCookie($user->password),
            'remember' => $remember,
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ]);
    }

    /** The account waiting for its code. Null once expired, or if its password changed or its second factor was removed since. */
    public function user(Session $session): ?User
    {
        $pending = $session->get(self::SESSION_KEY);

        if ($pending === null) {
            return null;
        }

        $user = $pending['expires_at'] > now()->getTimestamp() ? User::find($pending['user_id']) : null;

        if (! $user?->hasTwoFactorEnabled() || ! hash_equals($pending['password'], Auth::hashPasswordForCookie($user->password))) {
            $session->forget(self::SESSION_KEY);

            return null;
        }

        return $user;
    }

    /** Opens the session, and only now the "remember me" cookie asked for with the password. */
    public function complete(Session $session, User $user): void
    {
        $pending = $session->pull(self::SESSION_KEY);

        // Also regenerates the session id.
        Auth::login($user, $pending['remember']);
    }
}
