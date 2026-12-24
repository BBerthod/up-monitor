<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesTwoFactor;
use Tests\TestCase;

class DisableTwoFactorCommandTest extends TestCase
{
    use RefreshDatabase;
    use UsesTwoFactor;

    public function test_it_lets_the_owner_back_in_with_the_password_alone(): void
    {
        [$user] = $this->protectedUser();
        [$other] = $this->protectedUser();

        $this->artisan('users:disable-two-factor', ['email' => $user->email])
            ->expectsOutputToContain('Second factor removed')
            ->assertSuccessful();

        $this->assertSignedIn($this->enterPassword($user));
        $this->assertTrue($other->fresh()->hasTwoFactorEnabled());
    }

    public function test_it_works_when_the_secret_can_no_longer_be_decrypted(): void
    {
        [$user] = $this->protectedUser();
        DB::table('two_factor_authentications')->update(['secret' => 'unreadable']);

        $this->artisan('users:disable-two-factor', ['email' => $user->email])->assertSuccessful();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_it_says_when_there_is_nothing_to_remove_or_no_such_account(): void
    {
        $this->artisan('users:disable-two-factor', ['email' => $this->user()->email])
            ->expectsOutputToContain('no second factor')
            ->assertSuccessful();
        $this->artisan('users:disable-two-factor', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
