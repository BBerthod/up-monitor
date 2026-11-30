<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Team;
use App\Models\User;
use App\Services\Tascinx\TascinxTaskService;
use App\Services\TeamSettings;
use App\Services\Vikunja\VikunjaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamAlertSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_override_wins_over_config(): void
    {
        config()->set('monitoring.deploy_silence_minutes', 10);
        $team = Team::factory()->create(['settings' => ['deploy_silence_minutes' => 30]]);

        $settings = app(TeamSettings::class);

        $this->assertSame(30, $settings->get($team, 'deploy_silence_minutes'));
        $this->assertSame(30, $settings->get($team->id, 'deploy_silence_minutes'));
    }

    public function test_missing_or_null_values_fall_back_to_config(): void
    {
        config()->set('monitoring.kpi_regression_minor_7d', -12);
        config()->set('vikunja.buckets.todo', 'Backlog');
        $team = Team::factory()->create(['settings' => ['kpi_regression_minor_7d' => null]]);

        $settings = app(TeamSettings::class);

        $this->assertSame(-12.0, $settings->get($team, 'kpi_regression_minor_7d'));
        $this->assertSame('Backlog', $settings->get($team, 'vikunja_bucket_todo'));
        $this->assertSame(-12.0, $settings->get(null, 'kpi_regression_minor_7d'));
    }

    public function test_false_override_is_kept_over_an_enabled_config_default(): void
    {
        config()->set('vikunja.enabled', true);
        config()->set('vikunja.token', 'secret');
        $off = Team::factory()->create(['settings' => ['vikunja_enabled' => false]]);
        $inherit = Team::factory()->create();

        $client = app(VikunjaClient::class);

        $this->assertFalse($client->isConfigured($off));
        $this->assertTrue($client->isConfigured($inherit));
    }

    public function test_tascinx_can_be_switched_off_per_team_but_not_on_without_the_env(): void
    {
        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'secret');
        config()->set('tascinx.board_id', '01990000-0000-7000-8000-0000000000b1');
        $off = Team::factory()->create(['settings' => ['tascinx_enabled' => false]]);
        $inherit = Team::factory()->create();

        $service = app(TascinxTaskService::class);

        $this->assertFalse($service->isEnabledFor($off));
        $this->assertTrue($service->isEnabledFor($inherit));

        config()->set('tascinx.enabled', false);
        $on = Team::factory()->create(['settings' => ['tascinx_enabled' => true]]);
        $this->assertFalse($service->isEnabledFor($on), 'the env switch stays the master');
    }

    public function test_the_tascinx_switch_is_saved_and_never_carries_a_secret(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), [
                'tascinx_enabled' => false,
                'tascinx_service_key' => 'key_leak',
                'tascinx_base_url' => 'https://evil.example',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(['tascinx_enabled' => false], $team->refresh()->settings);
    }

    public function test_unknown_key_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(TeamSettings::class)->get(null, 'vikunja_api_token');
    }

    public function test_edit_page_exposes_overrides_and_defaults(): void
    {
        config()->set('monitoring.notification_cooldown_minutes', 5);
        $team = Team::factory()->create(['settings' => ['deploy_silence_minutes' => 20]]);
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->get(route('settings.alerts.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Alerts')
                ->where('overrides.deploy_silence_minutes', 20)
                ->where('defaults.notification_cooldown_minutes', 5));
    }

    public function test_update_persists_valid_values_and_clears_empty_ones(): void
    {
        $team = Team::factory()->create(['settings' => ['deploy_silence_minutes' => 20]]);
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), [
                'deploy_silence_minutes' => null,
                'notification_cooldown_minutes' => 15,
                'kpi_regression_major_30d' => -35.5,
                'what_changed_significance_pct' => 8,
                'perf_critical_lcp_ms' => 9000,
                'vikunja_enabled' => true,
                'vikunja_fallback_project_id' => 7,
                'vikunja_bucket_todo' => 'Backlog',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $settings = $team->refresh()->settings;
        $this->assertSame(15, $settings['notification_cooldown_minutes']);
        $this->assertSame(-35.5, $settings['kpi_regression_major_30d']);
        $this->assertTrue($settings['vikunja_enabled']);
        $this->assertSame('Backlog', $settings['vikunja_bucket_todo']);
        $this->assertArrayNotHasKey('deploy_silence_minutes', $settings);
    }

    public function test_update_rejects_out_of_range_values(): void
    {
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), [
                'deploy_silence_minutes' => 1441,
                'notification_cooldown_minutes' => -1,
                'kpi_regression_minor_7d' => 5,
                'kpi_regression_major_7d' => -101,
                'what_changed_significance_pct' => 0,
                'perf_critical_lcp_ms' => 999,
                'vikunja_fallback_project_id' => 0,
                'vikunja_bucket_todo' => str_repeat('a', 101),
            ])
            ->assertSessionHasErrors([
                'deploy_silence_minutes',
                'notification_cooldown_minutes',
                'kpi_regression_minor_7d',
                'kpi_regression_major_7d',
                'what_changed_significance_pct',
                'perf_critical_lcp_ms',
                'vikunja_fallback_project_id',
                'vikunja_bucket_todo',
            ]);

        $this->assertNull($user->team->refresh()->settings);
    }

    public function test_user_without_a_team_is_refused(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), ['deploy_silence_minutes' => 5])
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('settings.alerts.edit'))->assertRedirect(route('login'));
    }

    public function test_update_only_touches_the_current_users_team(): void
    {
        $other = Team::factory()->create();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), ['deploy_silence_minutes' => 5, 'team_id' => $other->id])
            ->assertSessionHasNoErrors();

        $this->assertNull($other->refresh()->settings);
        $this->assertSame(5, $user->team->refresh()->settings['deploy_silence_minutes']);
    }

    public function test_vikunja_secrets_are_never_accepted_or_stored(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->put(route('settings.alerts.update'), [
                'deploy_silence_minutes' => 5,
                'vikunja_token' => 'tk_leak',
                'vikunja_api_token' => 'tk_leak',
                'vikunja_base_url' => 'https://evil.example/api/v1',
            ])
            ->assertSessionHasNoErrors();

        $stored = json_encode($team->refresh()->settings);
        $this->assertStringNotContainsString('tk_leak', $stored);
        $this->assertStringNotContainsString('evil.example', $stored);
        $this->assertSame(['deploy_silence_minutes' => 5], $team->settings);
    }
}
