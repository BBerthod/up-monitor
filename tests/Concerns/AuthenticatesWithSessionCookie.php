<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Authenticate the way a browser does after logging in: a stored session and
 * the session cookie, with nothing left in memory.
 *
 * actingAs() sets the user on the guard directly. Sanctum's guard falls back
 * on that in-memory web user, so a route behind auth:sanctum answers 200 in a
 * test while a real browser, whose session is only started by the web
 * middleware group, gets a 401. Tests that care about which middleware group a
 * JSON route lives in must go through this helper instead.
 */
trait AuthenticatesWithSessionCookie
{
    /** CSRF token stored in the last session built by withSessionCookieFor(). */
    protected ?string $sessionCsrfToken = null;

    protected function withSessionCookieFor(User $user): static
    {
        // The array driver keeps its data in the driver instance; a stored
        // session has to survive the in-memory reset below.
        config(['session.driver' => 'database']);
        $this->forgetSessionAndAuthState();

        $session = $this->app['session']->driver();
        $session->start();
        $session->put(Auth::guard('web')->getName(), $user->getAuthIdentifier());
        $this->sessionCsrfToken = $session->token();
        $session->save();

        $this->forgetSessionAndAuthState();

        // withCredentials(): getJson() and friends drop cookies otherwise.
        return $this->withCredentials()->withCookie(config('session.cookie'), $session->getId());
    }

    private function forgetSessionAndAuthState(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }
}
