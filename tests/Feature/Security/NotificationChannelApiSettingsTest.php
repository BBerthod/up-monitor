<?php

namespace Tests\Feature\Security;

use App\Enums\ChannelType;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use App\Services\Telegram\TelegramValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationChannelApiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function actingTeamUser(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        Sanctum::actingAs($user, ['*']);

        return [$team, $user];
    }

    public function test_update_rejects_a_non_http_webhook_url_without_type_in_request(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", [
            'settings' => ['url' => 'ftp://10.0.0.5/admin'],
        ])->assertUnprocessable()->assertJsonValidationErrors('settings.url');
    }

    public function test_update_validates_settings_against_the_stored_type(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", [
            'settings' => ['unrelated' => 'x'],
        ])->assertUnprocessable()->assertJsonValidationErrors('settings.url');
    }

    public function test_update_drops_unknown_settings_keys(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", [
            'settings' => ['url' => 'https://hooks.example.com/x', 'injected' => 'y'],
        ])->assertOk();

        $this->assertSame(['url' => 'https://hooks.example.com/x'], $channel->fresh()->settings);
    }

    public function test_renaming_without_settings_still_works(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", ['name' => 'Renamed'])->assertOk();

        $this->assertSame('Renamed', $channel->fresh()->name);
    }

    public function test_changing_the_type_requires_new_settings(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", ['type' => 'slack'])
            ->assertUnprocessable()->assertJsonValidationErrors('settings');

        $this->assertSame(ChannelType::WEBHOOK, $channel->fresh()->type);
    }

    public function test_renaming_while_resending_the_same_type_still_works(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);

        $this->putJson("/api/notification-channels/{$channel->id}", ['name' => 'Renamed', 'type' => 'webhook'])
            ->assertOk();

        $this->assertSame('Renamed', $channel->fresh()->name);
    }

    public function test_telegram_settings_update_without_type_is_checked_with_telegram(): void
    {
        [$team] = $this->actingTeamUser();
        $channel = NotificationChannel::factory()->telegram()->create(['team_id' => $team->id]);
        $this->mock(TelegramValidator::class, function ($mock): void {
            $mock->shouldReceive('validateChat')->once()->with('999:new-token', '-42')
                ->andReturn(['ok' => false, 'title' => null, 'error' => 'Chat not found.']);
        });

        $this->putJson("/api/notification-channels/{$channel->id}", [
            'settings' => ['bot_token' => '999:new-token', 'chat_id' => '-42'],
        ])->assertUnprocessable();

        $this->assertSame('-1001234567890', $channel->fresh()->settings['chat_id']);
    }

    public function test_create_rejects_a_non_http_slack_url(): void
    {
        $this->actingTeamUser();

        $this->postJson('/api/notification-channels', [
            'name' => 'Slack',
            'type' => 'slack',
            'settings' => ['webhook_url' => 'ftp://10.0.0.5/'],
        ])->assertUnprocessable()->assertJsonValidationErrors('settings.webhook_url');
    }
}
