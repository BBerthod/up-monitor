<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Team;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/**
 * Accounts with a second factor, and one cookie jar per browser: every request goes through
 * a stored session, because actingAs() would share a single in-memory one.
 */
trait UsesTwoFactor
{
    use AuthenticatesWithSessionCookie;

    protected function setUpUsesTwoFactor(): void
    {
        $this->withoutVite();
        // Codes change every 30 seconds: the clock only moves when a test says so.
        $this->travelTo(now()->startOfMinute());
        config(['session.driver' => 'database']);
    }

    protected function user(string $role = 'member'): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id, 'role' => $role]);
    }

    /** @return array{User, string, list<string>} The account, its secret and its recovery codes. */
    protected function protectedUser(string $role = 'member'): array
    {
        $user = $this->user($role);
        $service = app(TwoFactorService::class);
        $service->prepare($user);
        $secret = $user->twoFactor->secret;
        $recoveryCodes = $service->confirm($user, $this->codeFor($secret), '203.0.113.1');
        $this->assertNotNull($recoveryCodes);

        // The activation spent the current code and used up one attempt.
        $this->travel(2)->minutes();

        return [$user, $secret, $recoveryCodes];
    }

    protected function codeFor(string $secret, int $stepsFromNow = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) + $stepsFromNow);
    }

    protected function wrongCodeFor(string $secret): string
    {
        $valid = array_map(fn (int $steps): string => $this->codeFor($secret, $steps), [-1, 0, 1]);

        return collect(['000000', '111111', '222222', '333333'])->diff($valid)->first();
    }

    /** @return array<string, string> Cookies of a browser that has given the right password. */
    protected function enterPassword(User $user, bool $remember = false, string $password = 'password'): array
    {
        $response = $this->useBrowser([])->post('/login', [
            'email' => $user->email,
            'password' => $password,
            'remember' => $remember,
        ])->assertRedirect(route($user->fresh()->hasTwoFactorEnabled() ? 'two-factor.challenge' : 'dashboard'));

        return $this->cookiesOf($response);
    }

    /** @param  array<string, string>  $cookies */
    protected function enterCode(array $cookies, string $code): TestResponse
    {
        return $this->useBrowser($cookies)->from(route('two-factor.challenge'))->post(route('two-factor.challenge.store'), ['code' => $code]);
    }

    /** @param  array<string, string>  $cookies */
    protected function assertSignedIn(array $cookies): void
    {
        $this->useBrowser($cookies)->get(route('profile.edit'))->assertOk();
    }

    /** @param  array<string, string>  $cookies */
    protected function assertSignedOut(array $cookies): void
    {
        $this->useBrowser($cookies)->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    /** @param  array<string, string>  $cookies */
    protected function useBrowser(array $cookies): static
    {
        $this->forgetSessionAndAuthState();
        // It keeps the session it was built with, and would flash messages into the previous one.
        $this->app->forgetInstance('redirect');
        $this->defaultCookies = $cookies;

        return $this;
    }

    /** @return array<string, string> */
    protected function cookiesOf(TestResponse $response): array
    {
        $cookies = [];
        foreach ([config('session.cookie'), $this->recallerName()] as $name) {
            if ($cookie = $response->getCookie($name)) {
                $cookies[$name] = $cookie->getValue();
            }
        }

        return $cookies;
    }

    protected function recallerName(): string
    {
        return Auth::guard('web')->getRecallerName();
    }
}
