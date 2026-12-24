<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesTwoFactor;
use Tests\TestCase;

class TwoFactorSetupTest extends TestCase
{
    use RefreshDatabase;
    use UsesTwoFactor;

    public function test_the_setup_asks_for_the_password_again(): void
    {
        $user = $this->user();
        $browser = $this->enterPassword($user);

        $this->useBrowser($browser)->post(route('profile.two-factor.store'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->useBrowser($browser)->get(route('profile.two-factor.show'))->assertRedirect(route('profile.edit'));

        $this->assertDatabaseCount('two_factor_authentications', 0);
    }

    public function test_the_setup_page_shows_the_key_and_a_qr_code_made_here(): void
    {
        $user = $this->user();
        $browser = $this->startSetup($user);

        $this->useBrowser($browser)->get(route('profile.two-factor.show'))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Profile/TwoFactorSetup')
                ->where('secret', $user->twoFactor()->first()->secret)
                ->where('qrCode', fn (string $svg): bool => str_starts_with($svg, '<?xml') && str_contains($svg, '<svg'))
                ->etc())
            ->assertSee('encryptHistory&quot;:true', escape: false);
    }

    public function test_only_the_browser_that_gave_the_password_sees_the_key(): void
    {
        $user = $this->user();
        $other = $this->enterPassword($user);
        $this->startSetup($user);

        $this->useBrowser($other)->get(route('profile.two-factor.show'))->assertRedirect(route('profile.edit'));
    }

    public function test_the_second_factor_is_enabled_by_a_right_code_only(): void
    {
        $user = $this->user();
        $browser = $this->startSetup($user);
        $secret = $user->twoFactor()->first()->secret;

        $this->useBrowser($browser)->put(route('profile.two-factor.confirm'), ['code' => $this->wrongCodeFor($secret)])
            ->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());

        $this->useBrowser($browser)->put(route('profile.two-factor.confirm'), ['code' => $this->codeFor($secret)])
            ->assertRedirect(route('profile.two-factor.recovery-codes'));
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_the_eight_recovery_codes_are_shown_once(): void
    {
        $user = $this->user();
        $browser = $this->enable($user);
        $codes = [];

        $this->useBrowser($browser)->get(route('profile.two-factor.recovery-codes'))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(function (AssertableInertia $page) use (&$codes): void {
                $codes = $page->component('Profile/RecoveryCodes')->toArray()['props']['codes'];
            });
        $this->assertCount(8, array_unique($codes));

        $this->useBrowser($browser)->get(route('profile.two-factor.recovery-codes'))->assertRedirect(route('profile.edit'));
        $this->enterCode($this->enterPassword($user), $codes[0])->assertRedirect(route('dashboard'));
    }

    public function test_enabling_ends_the_sessions_opened_with_the_password_alone(): void
    {
        $user = $this->user();
        $other = $this->enterPassword($user, remember: true);
        $rememberedOnly = [$this->recallerName() => $other[$this->recallerName()]];

        $current = $this->enable($user, $this->enterPassword($user, remember: true));

        $this->assertSignedIn($current);
        $this->assertSignedIn([$this->recallerName() => $current[$this->recallerName()]]);
        $this->assertSignedOut($other);
        $this->assertSignedOut($rememberedOnly);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_enabling_does_not_remember_a_browser_that_did_not_ask_for_it(): void
    {
        $this->assertArrayNotHasKey($this->recallerName(), $this->enable($this->user()));
    }

    public function test_the_setup_expires_after_ten_minutes(): void
    {
        $user = $this->user();
        $browser = $this->startSetup($user);
        $this->travel(10)->minutes();

        $this->useBrowser($browser)->get(route('profile.two-factor.show'))->assertRedirect(route('profile.edit'));
        $this->useBrowser($browser)->put(route('profile.two-factor.confirm'), ['code' => $this->codeFor($user->twoFactor()->first()->secret)])
            ->assertRedirect(route('profile.edit'));
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_a_password_changed_during_the_setup_is_never_put_back(): void
    {
        $user = $this->user();
        $browser = $this->startSetup($user);
        $this->useBrowser($browser)->put(route('profile.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->useBrowser($browser)->put(route('profile.two-factor.confirm'), ['code' => $this->codeFor($user->twoFactor()->first()->secret)])
            ->assertRedirect(route('profile.edit'));

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_starting_again_on_a_protected_account_does_not_replace_its_secret(): void
    {
        [$user, $secret] = $this->protectedUser();
        $browser = $this->signIn($user, $secret);

        $this->useBrowser($browser)->post(route('profile.two-factor.store'), ['current_password' => 'password'])
            ->assertRedirect(route('profile.edit'));

        $this->assertSame($secret, $user->twoFactor()->first()->secret);
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_new_recovery_codes_need_the_password_and_replace_the_old_ones(): void
    {
        [$user, $secret, $oldCodes] = $this->protectedUser();
        $browser = $this->signIn($user, $secret);

        $this->useBrowser($browser)->post(route('profile.two-factor.recovery-codes.store'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->useBrowser($browser)->post(route('profile.two-factor.recovery-codes.store'), ['current_password' => 'password'])
            ->assertRedirect(route('profile.two-factor.recovery-codes'));
        $newCodes = $this->useBrowser($browser)->get(route('profile.two-factor.recovery-codes'))->inertiaProps('codes');

        $this->assertCount(8, $newCodes);
        $pending = $this->enterPassword($user);
        $this->enterCode($pending, $oldCodes[0])->assertSessionHasErrors('code');
        $this->enterCode($pending, $newCodes[0])->assertRedirect(route('dashboard'));
    }

    public function test_turning_it_off_needs_the_password_and_a_code(): void
    {
        [$user, $secret, $recoveryCodes] = $this->protectedUser();
        $browser = $this->signIn($user, $secret);
        $this->travel(2)->minutes();
        $turnOff = fn (array $data) => $this->useBrowser($browser)->delete(route('profile.two-factor.destroy'), $data);

        $turnOff(['current_password' => 'wrong', 'code' => $this->codeFor($secret)])->assertSessionHasErrors('current_password');
        $turnOff(['current_password' => 'password'])->assertSessionHasErrors('code');
        $turnOff(['current_password' => 'password', 'code' => $this->wrongCodeFor($secret)])->assertSessionHasErrors('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $turnOff(['current_password' => 'password', 'code' => $recoveryCodes[0]])->assertRedirect(route('profile.edit'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('two_factor_authentications', 0);
        $this->assertSignedIn($this->enterPassword($user));
    }

    public function test_the_attempts_to_turn_it_off_count_with_those_of_the_login(): void
    {
        [$user, $secret] = $this->protectedUser();
        $browser = $this->signIn($user, $secret);
        $pending = $this->enterPassword($user);
        $this->travel(2)->minutes();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->enterCode($pending, $this->wrongCodeFor($secret))->assertSessionHasErrors('code');
        }

        $this->useBrowser($browser)->delete(route('profile.two-factor.destroy'), ['current_password' => 'password', 'code' => $this->codeFor($secret)])
            ->assertSessionHasErrors('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_changing_the_password_keeps_the_second_factor(): void
    {
        [$user, $secret] = $this->protectedUser();
        $user->createToken('agent');
        $browser = $this->signIn($user, $secret);
        $this->travel(30)->seconds();
        $other = $this->signIn($user, $secret);

        $this->useBrowser($browser)->put(route('profile.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->assertSignedIn($browser);
        $this->assertSignedOut($other);
        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_two_requests_cannot_both_enable_the_same_setup(): void
    {
        $user = $this->user();
        $service = app(TwoFactorService::class);
        $service->prepare($user);
        $code = $this->codeFor($user->twoFactor->secret);

        $this->assertNotNull($service->confirm($user, $code, '203.0.113.1'));
        $this->assertNull($service->confirm($user, $code, '203.0.113.1'));
        $this->assertFalse($service->prepare($user));
    }

    /** @return array<string, string> */
    private function signIn(User $user, string $secret): array
    {
        return $this->cookiesOf($this->enterCode($this->enterPassword($user), $this->codeFor($secret))->assertRedirect(route('dashboard')));
    }

    /**
     * @param  array<string, string>|null  $browser
     * @return array<string, string>
     */
    private function startSetup(User $user, ?array $browser = null): array
    {
        $browser ??= $this->enterPassword($user);
        $this->useBrowser($browser)->post(route('profile.two-factor.store'), ['current_password' => 'password'])
            ->assertRedirect(route('profile.two-factor.show'));

        return $browser;
    }

    /**
     * @param  array<string, string>|null  $browser
     * @return array<string, string>
     */
    private function enable(User $user, ?array $browser = null): array
    {
        $browser = $this->startSetup($user, $browser);

        return $this->cookiesOf($this->useBrowser($browser)
            ->put(route('profile.two-factor.confirm'), ['code' => $this->codeFor($user->twoFactor()->first()->secret)])
            ->assertRedirect(route('profile.two-factor.recovery-codes')));
    }
}
