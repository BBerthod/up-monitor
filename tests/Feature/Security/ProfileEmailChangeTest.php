<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'name' => 'Before',
            'email' => 'before@example.com',
            'team_id' => Team::factory()->create()->id,
        ]);
    }

    public function test_changing_the_email_without_the_current_password_is_refused(): void
    {
        $this->actingAs($this->user)
            ->put(route('profile.update'), ['name' => 'After', 'email' => 'after@example.com'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('before@example.com', $this->user->fresh()->email);
        $this->assertSame('Before', $this->user->fresh()->name);
    }

    public function test_changing_the_email_with_a_wrong_password_is_refused(): void
    {
        $this->actingAs($this->user)
            ->put(route('profile.update'), [
                'name' => 'After',
                'email' => 'after@example.com',
                'current_password' => 'wrong-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('before@example.com', $this->user->fresh()->email);
    }

    public function test_changing_the_email_with_the_current_password_is_accepted(): void
    {
        $this->actingAs($this->user)
            ->put(route('profile.update'), [
                'name' => 'After',
                'email' => 'after@example.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('after@example.com', $this->user->fresh()->email);
        $this->assertSame('After', $this->user->fresh()->name);
    }

    public function test_changing_only_the_name_does_not_ask_for_the_password(): void
    {
        $this->actingAs($this->user)
            ->put(route('profile.update'), [
                'name' => 'After',
                'email' => 'before@example.com',
                'current_password' => '',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('After', $this->user->fresh()->name);
    }

    public function test_guesses_of_the_current_password_are_limited_across_both_forms(): void
    {
        $this->actingAs($this->user);

        for ($i = 0; $i < 3; $i++) {
            $this->put(route('profile.update'), [
                'name' => 'After',
                'email' => 'after@example.com',
                'current_password' => 'wrong-password',
            ])->assertSessionHasErrors('current_password');
            $this->put(route('profile.password'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasErrors('current_password');
        }

        $this->put(route('profile.password'), ['current_password' => 'password'])->assertTooManyRequests();
        $this->put(route('profile.update'), ['name' => 'After'])->assertTooManyRequests();
    }
}
