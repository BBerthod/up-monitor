<?php

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The settings page reads the user's team. A signed-in user without a team
 * used to get a 500 there; the page is now refused cleanly.
 */
class TeamlessSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_without_a_team_is_refused_the_settings_page(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->get(route('settings.index'))->assertForbidden();
    }

    public function test_a_user_without_a_team_is_refused_the_alert_settings_page(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->get(route('settings.alerts.edit'))->assertForbidden();
    }

    public function test_a_user_without_a_team_cannot_update_the_alert_settings(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->put(route('settings.alerts.update'), [])->assertForbidden();
    }

    public function test_a_user_without_a_team_cannot_update_the_team(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->put(route('settings.team.update'), ['name' => 'Example'])->assertForbidden();
    }

    public function test_a_user_without_a_team_cannot_purge_data(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)
            ->delete(route('settings.purge'), ['target' => 'checks', 'period' => 'all'])
            ->assertForbidden();
    }

    public function test_a_user_with_a_team_still_gets_the_settings_page(): void
    {
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->actingAs($user)->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/Index'));
    }
}
