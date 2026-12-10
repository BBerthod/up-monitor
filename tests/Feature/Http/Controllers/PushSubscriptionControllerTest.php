<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\PushSubscription;
use App\Models\Team;
use App\Models\User;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesWithSessionCookie;
use Tests\TestCase;

/**
 * Feature tests for the session-authenticated push subscription routes used by
 * usePushNotifications.ts.
 *
 * Covers:
 *  - a browser session can save and remove its subscription, while the
 *    token-only /api/push-subscriptions turns that same session away
 *  - guests are rejected
 *  - CSRF protection applies, and the X-XSRF-TOKEN header the composable
 *    sends satisfies it
 */
class PushSubscriptionControllerTest extends TestCase
{
    use AuthenticatesWithSessionCookie;
    use RefreshDatabase;

    private const PAYLOAD = [
        'endpoint' => 'https://push.example.com/subscription-1',
        'keys' => ['p256dh' => 'example-p256dh', 'auth' => 'example-auth'],
    ];

    // ──────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────

    private function createUserWithTeam(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    /**
     * Laravel skips CSRF checks under unit tests; put the real check back.
     */
    private function enforceCsrf(): void
    {
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    /**
     * The header value a browser sends: the XSRF-TOKEN cookie, as set by Laravel.
     */
    private function xsrfHeader(string $token): string
    {
        $encrypter = $this->app['encrypter'];

        return $encrypter->encrypt(CookieValuePrefix::create('XSRF-TOKEN', $encrypter->getKey()).$token, false);
    }

    // ──────────────────────────────────────────────────
    // Session authentication
    // ──────────────────────────────────────────────────

    public function test_browser_session_can_save_a_subscription(): void
    {
        $user = $this->createUserWithTeam();

        $this->withSessionCookieFor($user)
            ->postJson(route('push-subscriptions.store'), self::PAYLOAD)
            ->assertCreated();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'endpoint' => self::PAYLOAD['endpoint'],
        ]);
    }

    public function test_browser_session_can_remove_its_subscription(): void
    {
        $user = $this->createUserWithTeam();
        PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => self::PAYLOAD['endpoint'],
            'p256dh' => 'example-p256dh',
            'auth' => 'example-auth',
        ]);

        $this->withSessionCookieFor($user)
            ->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => self::PAYLOAD['endpoint']])
            ->assertOk();

        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => self::PAYLOAD['endpoint']]);
    }

    public function test_token_api_turns_the_browser_session_away(): void
    {
        $user = $this->createUserWithTeam();

        $this->withSessionCookieFor($user)
            ->postJson('/api/push-subscriptions', self::PAYLOAD)
            ->assertUnauthorized();

        $this->withSessionCookieFor($user)
            ->deleteJson('/api/push-subscriptions', ['endpoint' => self::PAYLOAD['endpoint']])
            ->assertUnauthorized();
    }

    // ──────────────────────────────────────────────────
    // Auth guard
    // ──────────────────────────────────────────────────

    public function test_guest_is_rejected(): void
    {
        $this->postJson(route('push-subscriptions.store'), self::PAYLOAD)->assertUnauthorized();
        $this->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => self::PAYLOAD['endpoint']])->assertUnauthorized();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    // ──────────────────────────────────────────────────
    // CSRF
    // ──────────────────────────────────────────────────

    public function test_request_without_csrf_token_is_refused(): void
    {
        $this->enforceCsrf();

        $this->withSessionCookieFor($this->createUserWithTeam())
            ->postJson(route('push-subscriptions.store'), self::PAYLOAD)
            ->assertStatus(419);

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_xsrf_header_from_the_cookie_is_accepted(): void
    {
        $this->enforceCsrf();

        $this->withSessionCookieFor($this->createUserWithTeam());

        $this->withHeader('X-XSRF-TOKEN', $this->xsrfHeader($this->sessionCsrfToken))
            ->postJson(route('push-subscriptions.store'), self::PAYLOAD)
            ->assertCreated();
    }
}
