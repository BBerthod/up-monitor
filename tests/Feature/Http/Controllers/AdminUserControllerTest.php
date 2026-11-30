<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUserControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role = UserRole::MEMBER, ?Team $team = null): User
    {
        $team ??= Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $user->role = $role;
        $user->save();

        return $user->fresh();
    }

    public function test_guest_cannot_access_admin_users(): void
    {
        $response = $this->get(route('admin.users.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_member_cannot_access_admin_users(): void
    {
        $user = $this->createUser(UserRole::MEMBER);

        $response = $this->actingAs($user)->get(route('admin.users.index'));

        $response->assertForbidden();
    }

    public function test_admin_can_view_users_index(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response->assertOk();
    }

    public function test_super_admin_can_view_users_index(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);

        $response = $this->actingAs($superAdmin)->get(route('admin.users.index'));

        $response->assertOk();
    }

    public function test_admin_can_create_user_with_member_role(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'member',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('success');

        $user = User::where('email', 'john@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals(UserRole::MEMBER, $user->role);
        $this->assertNotNull($user->team_id);
    }

    public function test_admin_cannot_assign_super_admin_role(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'super_admin',
        ]);

        $response->assertSessionHasErrors(['role']);
    }

    public function test_super_admin_can_assign_super_admin_role(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);

        $response = $this->actingAs($superAdmin)->post(route('admin.users.store'), [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'super_admin',
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $user = User::where('email', 'john@example.com')->first();
        $this->assertEquals(UserRole::SUPER_ADMIN, $user->role);
    }

    public function test_admin_can_update_member(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $member = $this->createUser(UserRole::MEMBER, $admin->team);

        $response = $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
        ]);
    }

    public function test_admin_cannot_update_another_admin(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $otherAdmin = $this->createUser(UserRole::ADMIN, $admin->team);

        $response = $this->actingAs($admin)->put(route('admin.users.update', $otherAdmin), [
            'name' => 'Hacked Name',
            'email' => 'hacked@example.com',
        ]);

        $response->assertForbidden();
    }

    public function test_admin_cannot_update_super_admin(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN, $admin->team);

        $response = $this->actingAs($admin)->put(route('admin.users.update', $superAdmin), [
            'name' => 'Hacked Name',
            'email' => 'hacked@example.com',
        ]);

        $response->assertForbidden();
    }

    public function test_super_admin_can_update_admin(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($superAdmin)->put(route('admin.users.update', $admin), [
            'name' => 'Updated Admin',
            'email' => $admin->email,
            'role' => 'member',
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $admin->refresh();
        $this->assertEquals(UserRole::MEMBER, $admin->role);
    }

    public function test_admin_can_delete_member(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $member = $this->createUser(UserRole::MEMBER, $admin->team);

        $response = $this->actingAs($admin)->delete(route('admin.users.destroy', $member));

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $member->id]);
    }

    public function test_admin_cannot_delete_another_admin(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $otherAdmin = $this->createUser(UserRole::ADMIN, $admin->team);

        $response = $this->actingAs($admin)->delete(route('admin.users.destroy', $otherAdmin));

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $otherAdmin->id]);
    }

    public function test_admin_cannot_delete_super_admin(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN, $admin->team);

        $response = $this->actingAs($admin)->delete(route('admin.users.destroy', $superAdmin));

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $superAdmin->id]);
    }

    public function test_super_admin_can_delete_admin(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($superAdmin)->delete(route('admin.users.destroy', $admin));

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $admin->id]);
    }

    public function test_admin_cannot_delete_self(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($admin)->delete(route('admin.users.destroy', $admin));

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_store_validates_required_fields(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), []);

        $response->assertSessionHasErrors(['name', 'email', 'password']);
    }

    public function test_store_validates_unique_email(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $existing = $this->createUser(UserRole::MEMBER);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'New User',
            'email' => $existing->email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_default_role_is_member(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Default Role User',
            'email' => 'default@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $user = User::where('email', 'default@example.com')->first();
        $this->assertEquals(UserRole::MEMBER, $user->role);
    }

    public function test_admin_only_lists_their_own_team(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $colleague = $this->createUser(UserRole::MEMBER, $admin->team);
        $stranger = $this->createUser(UserRole::MEMBER);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $emails = collect($response->viewData('page')['props']['users']['data'])->pluck('email');
        $this->assertTrue($emails->contains($colleague->email));
        $this->assertFalse($emails->contains($stranger->email));
    }

    public function test_super_admin_lists_every_team(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        $other = $this->createUser(UserRole::MEMBER);

        $response = $this->actingAs($superAdmin)->get(route('admin.users.index'));

        $emails = collect($response->viewData('page')['props']['users']['data'])->pluck('email');
        $this->assertTrue($emails->contains($other->email));
    }

    public function test_admin_cannot_edit_update_or_delete_a_user_of_another_team(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);
        $stranger = $this->createUser(UserRole::MEMBER);

        $this->actingAs($admin)->get(route('admin.users.edit', $stranger))->assertNotFound();
        $this->actingAs($admin)->put(route('admin.users.update', $stranger), [
            'name' => 'Takeover',
            'email' => 'takeover@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertForbidden();
        $this->actingAs($admin)->delete(route('admin.users.destroy', $stranger))->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $stranger->id, 'name' => $stranger->name, 'email' => $stranger->email]);
        $this->assertSame($stranger->password, $stranger->fresh()->password);
    }

    public function test_admin_creates_users_inside_their_own_team(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Colleague',
            'email' => 'colleague@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'member',
        ])->assertRedirect(route('admin.users.index'));

        $this->assertSame($admin->team_id, User::where('email', 'colleague@example.com')->first()->team_id);
    }

    public function test_show_route_is_not_exposed(): void
    {
        $admin = $this->createUser(UserRole::ADMIN);

        $this->actingAs($admin)->get('/admin/users/'.$admin->id)->assertStatus(405);
    }

    public function test_admin_without_a_team_gets_403_instead_of_a_500_on_create(): void
    {
        $admin = User::factory()->admin()->create(['team_id' => null]);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Orphan Maker',
            'email' => 'orphan@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'member',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'orphan@example.com']);
    }
}
