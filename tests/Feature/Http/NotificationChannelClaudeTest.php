<?php

namespace Tests\Feature\Http;

use App\Enums\ChannelType;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationChannelClaudeTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'sk-ant-oat01-test';

    private function createUser(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    private function claudeChannelFor(User $user, array $settings = []): NotificationChannel
    {
        return NotificationChannel::factory()->for($user->team)->create([
            'name' => 'Claude on-call',
            'type' => ChannelType::CLAUDE,
            'settings' => array_merge([
                'routine_id' => 'trig_test123',
                'token' => Crypt::encryptString(self::TOKEN),
                'max_per_hour' => 6,
            ], $settings),
        ]);
    }

    public function test_api_creates_claude_channel_with_encrypted_token(): void
    {
        Sanctum::actingAs($this->createUser(), ['*']);

        $response = $this->postJson('/api/notification-channels', [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => self::TOKEN],
        ]);

        $response->assertCreated();

        $channel = NotificationChannel::firstOrFail();
        $this->assertSame(ChannelType::CLAUDE, $channel->type);
        $this->assertSame('trig_test123', $channel->settings['routine_id']);
        $this->assertNotSame(self::TOKEN, $channel->settings['token']);
        $this->assertSame(self::TOKEN, Crypt::decryptString($channel->settings['token']));
        $this->assertSame(6, $channel->settings['max_per_hour']);
        $this->assertSame(self::TOKEN, $channel->claudeToken());
    }

    public function test_resource_never_exposes_the_token(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);

        $response = $this->getJson('/api/notification-channels/'.$channel->id);

        $response->assertOk();
        $body = $response->getContent();
        $this->assertStringNotContainsString(self::TOKEN, $body);
        $this->assertStringNotContainsString($channel->settings['token'], $body);
    }

    public function test_update_with_empty_token_keeps_the_stored_token(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);
        $stored = $channel->settings['token'];

        $response = $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => '', 'max_per_hour' => 10],
        ]);

        $response->assertOk();
        $channel->refresh();
        $this->assertSame(10, $channel->settings['max_per_hour']);
        $this->assertSame($stored, $channel->settings['token']);
        $this->assertSame(self::TOKEN, $channel->claudeToken());
    }

    public function test_web_update_with_empty_token_keeps_the_stored_token(): void
    {
        $user = $this->createUser();
        $channel = $this->claudeChannelFor($user);

        $response = $this->actingAs($user)->put(route('channels.update', $channel), [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => '', 'max_per_hour' => 10],
            'is_active' => true,
        ]);

        $response->assertRedirect(route('channels.index'));
        $channel->refresh();
        $this->assertSame(10, $channel->settings['max_per_hour']);
        $this->assertSame(self::TOKEN, $channel->claudeToken());
    }

    public function test_api_update_with_another_routine_requires_a_new_token(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);

        $response = $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_other456', 'token' => ''],
        ])->assertStatus(422);

        $this->assertSame(
            'A new token is required when the routine changes.',
            $response->json('errors')['settings.token'][0],
        );

        $this->assertSame('trig_test123', $channel->fresh()->settings['routine_id']);

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_other456', 'token' => 'sk-ant-oat01-new'],
        ])->assertOk();

        $channel->refresh();
        $this->assertSame('trig_other456', $channel->settings['routine_id']);
        $this->assertSame('sk-ant-oat01-new', $channel->claudeToken());
    }

    public function test_web_update_with_another_routine_requires_a_new_token(): void
    {
        $user = $this->createUser();
        $channel = $this->claudeChannelFor($user);
        $payload = fn (string $token) => [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_other456', 'token' => $token],
            'is_active' => true,
        ];

        $this->actingAs($user)->put(route('channels.update', $channel), $payload(''))
            ->assertSessionHasErrors(['settings.token' => 'A new token is required when the routine changes.']);

        $this->assertSame('trig_test123', $channel->fresh()->settings['routine_id']);

        $this->actingAs($user)->put(route('channels.update', $channel), $payload('sk-ant-oat01-new'))
            ->assertRedirect(route('channels.index'));

        $this->assertSame('trig_other456', $channel->fresh()->settings['routine_id']);
        $this->assertSame('sk-ant-oat01-new', $channel->fresh()->claudeToken());
    }

    public function test_update_with_new_token_replaces_it_encrypted(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => 'sk-ant-oat01-new'],
        ])->assertOk();

        $channel->refresh();
        $this->assertNotSame('sk-ant-oat01-new', $channel->settings['token']);
        $this->assertSame('sk-ant-oat01-new', $channel->claudeToken());
    }

    public function test_api_update_requires_a_token_when_a_channel_becomes_claude(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = NotificationChannel::factory()->ntfy()->for($user->team)->create();

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings.token']);

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => self::TOKEN],
        ])->assertOk();

        $this->assertSame(self::TOKEN, $channel->fresh()->claudeToken());
    }

    public function test_api_update_requires_a_token_when_the_stored_one_is_unreadable(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user, ['token' => 'plain']);

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings.token']);
    }

    public function test_web_update_requires_a_token_when_a_channel_becomes_claude(): void
    {
        $user = $this->createUser();
        $channel = NotificationChannel::factory()->ntfy()->for($user->team)->create();

        $this->actingAs($user)->put(route('channels.update', $channel), [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => ''],
            'is_active' => true,
        ])->assertSessionHasErrors(['settings.token']);

        $this->assertSame(ChannelType::NTFY, $channel->fresh()->type);

        $this->actingAs($user)->put(route('channels.update', $channel), [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => self::TOKEN],
            'is_active' => true,
        ])->assertRedirect(route('channels.index'));

        $this->assertSame(self::TOKEN, $channel->fresh()->claudeToken());
    }

    public function test_api_update_without_type_is_validated_against_the_stored_type(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'settings' => ['routine_id' => 'abc'],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings.routine_id']);

        $this->assertSame('trig_test123', $channel->fresh()->settings['routine_id']);
    }

    public function test_api_update_without_type_keeps_the_token_and_updates_settings(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user, ['*']);
        $channel = $this->claudeChannelFor($user);
        $stored = $channel->settings['token'];

        $this->putJson('/api/notification-channels/'.$channel->id, [
            'settings' => ['routine_id' => 'trig_test123', 'max_per_hour' => 12],
        ])->assertOk();

        $channel->refresh();
        $this->assertSame(12, $channel->settings['max_per_hour']);
        $this->assertSame($stored, $channel->settings['token']);
        $this->assertSame(self::TOKEN, $channel->claudeToken());
    }

    public function test_invalid_routine_id_is_rejected(): void
    {
        Sanctum::actingAs($this->createUser(), ['*']);

        $this->postJson('/api/notification-channels', [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'abc', 'token' => self::TOKEN],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings.routine_id']);
    }

    public function test_token_is_required_on_creation_and_max_per_hour_is_bounded(): void
    {
        Sanctum::actingAs($this->createUser(), ['*']);

        $this->postJson('/api/notification-channels', [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'max_per_hour' => 26],
        ])->assertStatus(422)->assertJsonValidationErrors(['settings.token', 'settings.max_per_hour']);
    }

    public function test_claude_token_is_null_when_missing_or_undecryptable(): void
    {
        $user = $this->createUser();

        $missing = $this->claudeChannelFor($user, ['token' => null]);
        $plain = $this->claudeChannelFor($user, ['token' => self::TOKEN]);

        $this->assertNull($missing->claudeToken());
        $this->assertNull($plain->claudeToken());
    }

    public function test_web_store_creates_claude_channel(): void
    {
        $user = $this->createUser();

        $response = $this->actingAs($user)->post(route('channels.store'), [
            'name' => 'Claude on-call',
            'type' => 'claude',
            'settings' => ['routine_id' => 'trig_test123', 'token' => self::TOKEN, 'max_per_hour' => '8'],
            'is_active' => true,
        ]);

        $response->assertRedirect(route('channels.index'));

        $channel = NotificationChannel::firstOrFail();
        $this->assertSame(ChannelType::CLAUDE, $channel->type);
        $this->assertNotSame(self::TOKEN, $channel->settings['token']);
        $this->assertSame(self::TOKEN, $channel->claudeToken());
        $this->assertSame(8, $channel->settings['max_per_hour']);
    }

    public function test_web_index_and_edit_do_not_expose_the_token(): void
    {
        $user = $this->createUser();
        $channel = $this->claudeChannelFor($user);

        $this->actingAs($user)->get(route('channels.index'))->assertOk();

        $response = $this->actingAs($user)->get(route('channels.edit', $channel));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('NotificationChannels/Edit')
            ->where('channel.settings.routine_id', 'trig_test123')
            ->missing('channel.settings.token'));
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
    }
}
