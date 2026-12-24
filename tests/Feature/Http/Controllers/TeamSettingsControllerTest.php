<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeamSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sla_target_is_accepted_persisted_and_returned_by_the_dashboard(): void
    {
        $team = Team::factory()->create(['name' => 'Original team']);
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->put(route('settings.team.update'), [
                'name' => 'This must not be changed by an SLA update',
                'sla_target' => 99.95,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Team updated.');

        $this->assertDatabaseHas('teams', [
            'id' => $team->id,
            'name' => 'Original team',
            'sla_target' => 99.95,
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('slaTarget', 99.95));
    }

    #[DataProvider('invalidSlaTargets')]
    public function test_invalid_sla_targets_are_rejected(mixed $slaTarget): void
    {
        $team = Team::factory()->create(['sla_target' => 99.90]);
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->from(route('settings.index'))
            ->put(route('settings.team.update'), ['sla_target' => $slaTarget])
            ->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('sla_target');

        $this->assertSame('99.90', $team->fresh()->sla_target);
    }

    public static function invalidSlaTargets(): array
    {
        return [
            'below minimum' => [89],
            'above maximum' => [101],
            'more than two decimals' => [99.999],
            'not numeric' => ['abc'],
        ];
    }

    public function test_user_cannot_update_another_teams_sla_target(): void
    {
        $otherTeam = Team::factory()->create(['sla_target' => 99.90]);
        $usersTeam = Team::factory()->create(['sla_target' => 98.00]);
        $user = User::factory()->create(['team_id' => $usersTeam->id]);

        $this->actingAs($user)
            ->put(route('settings.team.update'), [
                'team_id' => $otherTeam->id,
                'sla_target' => 99.95,
            ])
            ->assertRedirect();

        $this->assertSame('99.90', $otherTeam->fresh()->sla_target);
        $this->assertSame('99.95', $usersTeam->fresh()->sla_target);
    }

    #[DataProvider('tokenScopes')]
    public function test_each_token_scope_preset_grants_its_abilities(?string $scope, array $abilities): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->actingAs($user)
            ->post(route('settings.tokens.store'), array_filter(['name' => 'Claude', 'scope' => $scope]))
            ->assertRedirect()
            ->assertSessionHas('newToken');

        $this->assertSame($abilities, $user->tokens()->sole()->abilities);
    }

    public static function tokenScopes(): array
    {
        return [
            'full access' => ['full', ['*']],
            'no scope sent keeps full access' => [null, ['*']],
            'SEO read-only' => ['seo_read', ['seo:read']],
            'SEO read + write' => ['seo_write', ['seo:read', 'seo:write', 'keywords:write']],
        ];
    }

    #[DataProvider('invalidTokenScopes')]
    public function test_a_scope_outside_the_presets_is_rejected(mixed $scope): void
    {
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->actingAs($user)
            ->from(route('settings.index'))
            ->post(route('settings.tokens.store'), ['name' => 'Claude', 'scope' => $scope])
            ->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('scope');

        $this->assertSame(0, $user->tokens()->count());
    }

    public static function invalidTokenScopes(): array
    {
        return [
            'raw wildcard' => ['*'],
            'raw ability' => ['seo:read'],
            'unknown preset' => ['admin'],
            'array of abilities' => [['seo:read', 'monitors:write']],
        ];
    }

    public function test_a_seo_read_only_token_created_from_the_settings_cannot_manage_monitors(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $plainText = $this->actingAs($user)
            ->post(route('settings.tokens.store'), ['name' => 'Claude', 'scope' => 'seo_read'])
            ->assertSessionHas('newToken')
            ->getSession()->get('newToken');

        $this->app['auth']->forgetGuards();
        $this->withToken($plainText)->getJson('/api/sites')->assertOk();
        $this->withToken($plainText)->getJson('/api/monitors')->assertForbidden();
    }

    public function test_the_token_list_shows_the_scope_of_each_token(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $user->createToken('full', ['*']);
        $user->createToken('seo', ['seo:read']);
        $user->createToken('seo-write', ['keywords:write', 'seo:write', 'seo:read']);
        $user->createToken('custom', ['seo:read', 'sites:read']);

        $this->actingAs($user)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('tokens', 4)
                // Same creation second: compare by name, not by list order.
                ->where('tokens', fn ($tokens) => collect($tokens)->pluck('scope', 'name')->sortKeys()->all() === [
                    'custom' => 'seo:read, sites:read',
                    'full' => 'Full access',
                    'seo' => 'SEO read-only',
                    'seo-write' => 'SEO read + write',
                ])
                ->where('tokenScopes', [
                    ['value' => 'full', 'label' => 'Full access'],
                    ['value' => 'seo_read', 'label' => 'SEO read-only'],
                    ['value' => 'seo_write', 'label' => 'SEO read + write'],
                ]));
    }
}
