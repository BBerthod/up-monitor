<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesTwoFactor;
use Tests\TestCase;

class TwoFactorLoginTest extends TestCase
{
    use RefreshDatabase;
    use UsesTwoFactor;

    public function test_an_account_without_second_factor_signs_in_with_the_password_alone(): void
    {
        $cookies = $this->enterPassword($this->user(), remember: true);

        $this->assertArrayHasKey($this->recallerName(), $cookies);
        $this->assertSignedIn($cookies);
        $this->assertSignedIn([$this->recallerName() => $cookies[$this->recallerName()]]);
    }

    public function test_a_setup_never_confirmed_does_not_change_the_login(): void
    {
        $user = $this->user();
        app(TwoFactorService::class)->prepare($user);

        $this->assertSignedIn($this->enterPassword($user));
    }

    public function test_no_protected_route_answers_between_the_password_and_the_code(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$user] = $this->protectedUser('super_admin');
        $browser = $this->enterPassword($user, remember: true);

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            /** @var RouteDefinition $route */
            $middleware = $route->gatherMiddleware();
            $viaSession = in_array('auth', $middleware, true);

            if (! $viaSession && ! in_array('auth:sanctum', $middleware, true)) {
                continue;
            }

            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $response = $this->useBrowser($browser)->call($route->methods()[0], $uri, server: $viaSession ? [] : ['HTTP_ACCEPT' => 'application/json']);

            $viaSession ? $response->assertRedirect(route('login')) : $response->assertUnauthorized();
            $checked++;
        }

        $this->assertGreaterThan(100, $checked);
        $this->useBrowser($browser)->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/TwoFactorChallenge')->where('auth.user', null));
    }

    public function test_the_code_opens_a_new_session_and_leads_to_the_page_asked_for(): void
    {
        [$user, $secret] = $this->protectedUser();
        $sessionName = config('session.cookie');
        $visitor = $this->cookiesOf($this->useBrowser([])->get(route('settings.index'))->assertRedirect(route('login')));
        $pending = $this->cookiesOf($this->useBrowser($visitor)->post('/login', ['email' => $user->email, 'password' => 'password']));

        $response = $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('settings.index'));
        $signedIn = $this->cookiesOf($response);

        $this->assertNotSame($visitor[$sessionName], $pending[$sessionName]);
        $this->assertNotSame($pending[$sessionName], $signedIn[$sessionName]);
        $this->assertSignedIn($signedIn);
        $this->assertSignedOut($pending);
        $this->assertSignedOut($visitor);
    }

    public function test_remember_me_is_set_only_after_the_code(): void
    {
        [$user, $secret] = $this->protectedUser();
        $recaller = $this->recallerName();

        $pending = $this->enterPassword($user, remember: true);
        $this->assertArrayNotHasKey($recaller, $pending);
        $refused = $this->cookiesOf($this->enterCode($pending, $this->wrongCodeFor($secret))->assertSessionHasErrors('code'));
        $this->assertArrayNotHasKey($recaller, $refused);

        $signedIn = $this->cookiesOf($this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('dashboard')));
        $this->assertArrayHasKey($recaller, $signedIn);
        $this->assertSignedIn([$recaller => $signedIn[$recaller]]);
    }

    public function test_remember_me_stays_off_when_it_was_not_asked_for(): void
    {
        [$user, $secret] = $this->protectedUser();

        $signedIn = $this->cookiesOf($this->enterCode($this->enterPassword($user), $this->codeFor($secret)));

        $this->assertArrayNotHasKey($this->recallerName(), $signedIn);
    }

    public function test_the_challenge_needs_the_password_first_and_never_trusts_an_account_named_by_the_browser(): void
    {
        [$user, $secret] = $this->protectedUser();

        $this->useBrowser([])->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $response = $this->useBrowser([])->post(route('two-factor.challenge.store'), [
            'code' => $this->codeFor($secret),
            'user_id' => $user->id,
            'email' => $user->email,
        ])->assertRedirect(route('login'));

        $this->assertSignedOut($this->cookiesOf($response));
    }

    public function test_the_challenge_expires_after_ten_minutes_whatever_happens_meanwhile(): void
    {
        [$user, $secret] = $this->protectedUser();
        $pending = $this->enterPassword($user);

        $this->travel(9)->minutes();
        $this->useBrowser($pending)->get(route('two-factor.challenge'))->assertOk();
        $this->enterCode($pending, $this->wrongCodeFor($secret))->assertSessionHasErrors('code');

        $this->travel(1)->minutes();
        $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('login'));
        $this->assertSignedOut($pending);
    }

    public function test_the_challenge_ends_when_the_password_changes_or_the_second_factor_is_removed(): void
    {
        [$user, $secret] = $this->protectedUser();
        $pending = $this->enterPassword($user);
        $user->update(['password' => 'new-password']);
        $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('login'));

        $pending = $this->enterPassword($user, password: 'new-password');
        app(TwoFactorService::class)->disable($user);
        $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('login'));
        $this->assertSignedOut($pending);
    }

    #[DataProvider('clockDrifts')]
    public function test_the_clock_may_be_off_by_one_step_at_most(int $steps, bool $accepted): void
    {
        [$user, $secret] = $this->protectedUser();
        $response = $this->enterCode($this->enterPassword($user), $this->codeFor($secret, $steps));

        $accepted ? $response->assertRedirect(route('dashboard')) : $response->assertSessionHasErrors('code');
    }

    /** @return array<string, array{int, bool}> */
    public static function clockDrifts(): array
    {
        return [
            'two steps late' => [-2, false],
            'one step late' => [-1, true],
            'one step early' => [1, true],
            'two steps early' => [2, false],
        ];
    }

    public function test_an_app_code_already_used_is_refused_along_with_older_ones(): void
    {
        [$user, $secret] = $this->protectedUser();
        $code = $this->codeFor($secret);
        $older = $this->codeFor($secret, -1);
        $this->enterCode($this->enterPassword($user), $code)->assertRedirect(route('dashboard'));

        $pending = $this->enterPassword($user);
        $this->enterCode($pending, $code)->assertSessionHasErrors('code');
        $this->enterCode($pending, $older)->assertSessionHasErrors('code');

        $this->travel(30)->seconds();
        $this->enterCode($pending, $code)->assertSessionHasErrors('code');
        $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('dashboard'));
    }

    public function test_a_recovery_code_signs_in_once_however_it_is_typed(): void
    {
        [$user, , $recoveryCodes] = $this->protectedUser();
        $typed = ' '.strtoupper(str_replace('-', ' ', $recoveryCodes[3])).' ';

        $this->assertSignedIn($this->cookiesOf($this->enterCode($this->enterPassword($user), $typed)->assertRedirect(route('dashboard'))));

        $pending = $this->enterPassword($user);
        $this->enterCode($pending, $recoveryCodes[3])->assertSessionHasErrors('code');
        $this->enterCode($pending, $recoveryCodes[4])->assertRedirect(route('dashboard'));
        $this->assertCount(6, $user->twoFactor()->first()->recovery_codes);
    }

    public function test_attempts_are_limited_per_account_from_any_address(): void
    {
        [$user, $secret] = $this->protectedUser();
        $pending = $this->enterPassword($user);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$attempt}"]);
            $this->enterCode($pending, $this->wrongCodeFor($secret))->assertSessionHasErrors('code');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99']);
        $otherBrowser = $this->enterPassword($user);
        $this->enterCode($otherBrowser, $this->codeFor($secret))
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again in 1 minute.']);
        $this->assertSignedOut($otherBrowser);

        $this->travel(61)->seconds();
        $this->enterCode($otherBrowser, $this->codeFor($secret))->assertRedirect(route('profile.edit'));
    }

    public function test_attempts_are_limited_per_account_over_an_hour(): void
    {
        [$user, $secret] = $this->protectedUser();

        // One attempt was spent by the activation.
        for ($attempt = 1; $attempt <= 19; $attempt++) {
            $this->travel(61)->seconds();
            $this->enterCode($this->enterPassword($user), $this->wrongCodeFor($secret))->assertSessionHasErrors('code');
        }

        $this->travel(61)->seconds();
        $this->enterCode($this->enterPassword($user), $this->codeFor($secret))->assertSessionHasErrors('code');

        $this->travel(1)->hours();
        $this->enterCode($this->enterPassword($user), $this->codeFor($secret))->assertRedirect(route('dashboard'));
    }

    public function test_attempts_are_limited_per_address_across_accounts(): void
    {
        $accounts = [$this->protectedUser(), $this->protectedUser(), $this->protectedUser()];
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);

        foreach ([[0, 5], [1, 5]] as [$index, $attempts]) {
            [$user, $secret] = $accounts[$index];
            $pending = $this->enterPassword($user);
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                $this->enterCode($pending, $this->wrongCodeFor($secret))->assertSessionHasErrors('code');
            }
        }

        [$user, $secret] = $accounts[2];
        $pending = $this->enterPassword($user);
        $this->enterCode($pending, $this->codeFor($secret))->assertSessionHasErrors('code');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
        $this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('dashboard'));
    }

    public function test_resetting_the_password_still_asks_for_the_code_and_keeps_the_second_factor(): void
    {
        [$user, $secret] = $this->protectedUser();
        $other = $this->cookiesOf($this->enterCode($this->enterPassword($user), $this->codeFor($secret)));
        $this->assertSignedIn($other);
        $this->travel(30)->seconds();

        $response = $this->useBrowser([])->post(route('password.update'), [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('two-factor.challenge'));
        $pending = $this->cookiesOf($response);

        $this->assertSignedOut($pending);
        $this->assertSignedOut($other);
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertSignedIn($this->cookiesOf($this->enterCode($pending, $this->codeFor($secret))->assertRedirect(route('profile.edit'))));
    }

    public function test_a_wrong_password_is_refused_before_any_mention_of_the_second_factor(): void
    {
        [$user] = $this->protectedUser();

        $response = $this->useBrowser([])->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);

        $this->useBrowser($this->cookiesOf($response))->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    public function test_the_pending_account_is_stored_on_the_server_only(): void
    {
        [$user] = $this->protectedUser();
        $pending = $this->enterPassword($user, remember: true);

        $this->assertSame([config('session.cookie')], array_keys($pending));
        $this->assertStringContainsString(
            'two_factor_login',
            base64_decode(DB::table('sessions')->where('id', $pending[config('session.cookie')])->value('payload')),
        );
    }
}
