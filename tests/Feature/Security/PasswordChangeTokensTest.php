<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordChangeTokensTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->user->createToken('agent');
        $this->user->createToken('bot');
        $this->other = User::factory()->create(['team_id' => $this->user->team_id]);
        $this->other->createToken('someone else');
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function choices(): array
    {
        return [
            'not sent' => [[], 2],
            'unchecked' => [['revoke_tokens' => false], 2],
            'checked' => [['revoke_tokens' => true], 0],
        ];
    }

    #[DataProvider('choices')]
    public function test_the_profile_revokes_the_api_tokens_only_when_asked(array $choice, int $remaining): void
    {
        $this->actingAs($this->user)->put(route('profile.password'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ] + $choice)->assertSessionHasNoErrors();

        $this->assertSame($remaining, $this->user->tokens()->count());
        $this->assertSame(1, $this->other->tokens()->count());
    }

    #[DataProvider('choices')]
    public function test_the_reset_page_revokes_the_api_tokens_only_when_asked(array $choice, int $remaining): void
    {
        $this->post(route('password.update'), [
            'token' => Password::createToken($this->user),
            'email' => $this->user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ] + $choice)->assertRedirect(route('dashboard'));

        $this->assertSame($remaining, $this->user->tokens()->count());
        $this->assertSame(1, $this->other->tokens()->count());
    }

    public function test_a_refused_password_change_keeps_the_api_tokens(): void
    {
        $this->actingAs($this->user)->put(route('profile.password'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
            'revoke_tokens' => true,
        ])->assertSessionHasErrors('current_password');

        $this->assertSame(2, $this->user->tokens()->count());
    }
}
