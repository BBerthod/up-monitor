<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The admin form reaches the admin's own account: it must not be a way around the profile form. */
class AdminSelfUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create([
            'name' => 'Before',
            'email' => 'before@example.com',
            'team_id' => Team::factory()->create()->id,
        ]);
        $this->actingAs($this->admin);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function credentialChanges(): array
    {
        $password = ['password' => 'new-password', 'password_confirmation' => 'new-password'];

        return [
            'email' => [['email' => 'after@example.com']],
            'password' => [$password],
            'email, wrong current password' => [['email' => 'after@example.com', 'current_password' => 'wrong-password']],
            'password, wrong current password' => [$password + ['current_password' => 'wrong-password']],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('credentialChanges')]
    public function test_an_admin_cannot_change_their_own_credentials_without_the_current_password(array $change): void
    {
        $this->updateUser($this->admin, $change)->assertSessionHasErrors('current_password');

        $admin = $this->admin->fresh();
        $this->assertSame('before@example.com', $admin->email);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_an_admin_changes_their_own_credentials_with_the_current_password(): void
    {
        $this->updateUser($this->admin, [
            'email' => 'after@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        $admin = $this->admin->fresh();
        $this->assertSame('after@example.com', $admin->email);
        $this->assertTrue(Hash::check('new-password', $admin->password));
    }

    public function test_only_changing_their_own_name_does_not_ask_for_the_password(): void
    {
        $this->updateUser($this->admin, ['name' => 'After', 'password' => '', 'current_password' => ''])->assertSessionHasNoErrors();

        $this->assertSame('After', $this->admin->fresh()->name);
    }

    public function test_an_admin_still_resets_the_credentials_of_a_member(): void
    {
        $member = User::factory()->create(['team_id' => $this->admin->team_id]);

        $this->updateUser($member, [
            'email' => 'member@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->assertSame('member@example.com', $member->fresh()->email);
        $this->assertTrue(Hash::check('new-password', $member->fresh()->password));
    }

    public function test_guesses_share_the_limit_of_the_profile_form(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->updateUser($this->admin, ['email' => 'after@example.com', 'current_password' => 'wrong-password'])
                ->assertSessionHasErrors('current_password');
        }

        $this->updateUser($this->admin, ['current_password' => 'password'])->assertTooManyRequests();
        $this->put(route('profile.password'), ['current_password' => 'password'])->assertTooManyRequests();
    }

    /** @param  array<string, string>  $change */
    private function updateUser(User $user, array $change): TestResponse
    {
        return $this->put(route('admin.users.update', $user), $change + ['name' => $user->name, 'email' => $user->email]);
    }
}
