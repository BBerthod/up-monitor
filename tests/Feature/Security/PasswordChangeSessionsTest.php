<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\AuthenticatesWithSessionCookie;
use Tests\TestCase;

/**
 * Every request goes through a stored session and its cookies, one jar per
 * browser: actingAs() would share a single in-memory session between them.
 */
class PasswordChangeSessionsTest extends TestCase
{
    use AuthenticatesWithSessionCookie;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['session.driver' => 'database']);
    }

    public function test_changing_the_password_from_the_profile_keeps_only_the_current_session(): void
    {
        $user = $this->user();
        $current = $this->logIn($user);
        $other = $this->logIn($user, remember: true);
        $this->assertCount(2, $other);

        $this->useBrowser($current)->put(route('profile.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->useBrowser($current)->get(route('profile.edit'))->assertOk();
        $this->useBrowser($current)->get(route('profile.edit'))->assertOk();
        $this->useBrowser($other)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->useBrowser($other)->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    public function test_resetting_the_password_cuts_the_other_sessions_and_logs_the_user_in(): void
    {
        $user = $this->user();
        $other = $this->logIn($user);

        $response = $this->useBrowser([])->post(route('password.update'), [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('dashboard'));

        $this->useBrowser($this->cookiesOf($response))->get(route('profile.edit'))->assertOk();
        $this->useBrowser($other)->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    public function test_an_admin_changing_a_member_password_cuts_the_member_sessions(): void
    {
        $member = $this->user();
        $admin = User::factory()->admin()->create(['team_id' => $member->team_id]);
        $memberBrowser = $this->logIn($member);
        $adminBrowser = $this->logIn($admin);

        $this->useBrowser($adminBrowser)->put(route('admin.users.update', $member), [
            'name' => $member->name,
            'email' => $member->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('admin.users.index'));

        $this->useBrowser($adminBrowser)->get(route('profile.edit'))->assertOk();
        $this->useBrowser($memberBrowser)->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    public function test_an_admin_changing_their_own_password_stays_logged_in(): void
    {
        $admin = User::factory()->admin()->create(['team_id' => Team::factory()->create()->id]);
        $current = $this->logIn($admin);
        $other = $this->logIn($admin);

        $this->useBrowser($current)->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('admin.users.index'));

        $this->useBrowser($current)->get(route('profile.edit'))->assertOk();
        $this->useBrowser($other)->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    public function test_a_session_opened_without_a_password_fingerprint_survives_until_the_password_changes(): void
    {
        $user = $this->user();
        $this->withSessionCookieFor($user);

        $this->get(route('profile.edit'))->assertOk();

        $user->update(['password' => 'new-password']);
        $this->forgetSessionAndAuthState();

        $this->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    private function user(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    /** @return array<string, string> */
    private function logIn(User $user, bool $remember = false): array
    {
        $response = $this->useBrowser([])->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember,
        ])->assertRedirect(route('dashboard'));

        return $this->cookiesOf($response);
    }

    /** @param  array<string, string>  $cookies */
    private function useBrowser(array $cookies): static
    {
        $this->forgetSessionAndAuthState();
        $this->defaultCookies = $cookies;

        return $this;
    }

    /** @return array<string, string> */
    private function cookiesOf($response): array
    {
        $cookies = [];
        foreach ([config('session.cookie'), Auth::guard('web')->getRecallerName()] as $name) {
            if ($cookie = $response->getCookie($name)) {
                $cookies[$name] = $cookie->getValue();
            }
        }

        return $cookies;
    }
}
