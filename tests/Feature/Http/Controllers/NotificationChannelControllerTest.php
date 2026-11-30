<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\ChannelType;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\SecretRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class NotificationChannelControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthenticatedUser(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    public function test_channels_index_returns_200_with_email_recipients_as_array(): void
    {
        $user = $this->createAuthenticatedUser();

        NotificationChannel::factory()->for($user->team)->create([
            'type' => ChannelType::EMAIL,
            'settings' => ['recipients' => ['alice@example.com', 'bob@example.com']],
        ]);

        $response = $this->actingAs($user)->get(route('channels.index'));

        $response->assertStatus(200);
    }

    public function test_channels_index_returns_200_with_email_recipients_as_string(): void
    {
        $user = $this->createAuthenticatedUser();

        NotificationChannel::factory()->for($user->team)->create([
            'type' => ChannelType::EMAIL,
            'settings' => ['recipients' => 'alice@example.com, bob@example.com'],
        ]);

        $response = $this->actingAs($user)->get(route('channels.index'));

        $response->assertStatus(200);
    }

    public function test_ntfy_channel_can_be_created_with_on_call_flag(): void
    {
        $user = $this->createAuthenticatedUser();

        $response = $this->actingAs($user)->post(route('channels.store'), [
            'name' => 'Astreinte',
            'type' => 'ntfy',
            'settings' => ['topic' => 'up-alerts_1', 'oncall' => true],
            'is_active' => true,
        ]);

        $response->assertRedirect(route('channels.index'));
        $channel = NotificationChannel::where('name', 'Astreinte')->firstOrFail();
        $this->assertSame(ChannelType::NTFY, $channel->type);
        $this->assertTrue($channel->settings['oncall']);
    }

    public function test_ntfy_channel_rejects_invalid_topic(): void
    {
        $user = $this->createAuthenticatedUser();

        $response = $this->actingAs($user)->post(route('channels.store'), [
            'name' => 'Astreinte',
            'type' => 'ntfy',
            'settings' => ['topic' => 'bad topic/../x'],
            'is_active' => true,
        ]);

        $response->assertSessionHasErrors('settings.topic');
    }

    public function test_channels_index_lists_ntfy_channels(): void
    {
        $user = $this->createAuthenticatedUser();
        NotificationChannel::factory()->ntfy(oncall: true)->for($user->team)->create();

        $this->actingAs($user)->get(route('channels.index'))->assertStatus(200);
    }

    public function test_failed_channel_test_does_not_echo_the_exception_message(): void
    {
        $team = \App\Models\Team::factory()->create();
        $user = \App\Models\User::factory()->create(['team_id' => $team->id]);
        $channel = NotificationChannel::factory()->webhook()->create([
            'team_id' => $team->id,
            'settings' => ['url' => 'https://hooks.example.com/x'],
        ]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('LEAKED-RESPONSE-BODY', 500)]);

        $response = $this->actingAs($user)->post("/channels/{$channel->id}/test");

        $response->assertSessionHas('error');
        $this->assertStringNotContainsString('LEAKED-RESPONSE-BODY', session('error'));
    }

    public function test_failed_channel_test_redacts_secrets_from_the_log(): void
    {
        $user = $this->createAuthenticatedUser();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $user->team_id]);
        $this->mock(NotificationService::class)->shouldReceive('sendTestNotification')
            ->andThrow(new RuntimeException('POST https://hook:example-webhook-secret@hooks.example.com/x failed'));
        Log::spy();

        $this->actingAs($user)->post("/channels/{$channel->id}/test")->assertSessionHas('error');

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Channel test notification failed'
            && ! str_contains($context['error'], 'example-webhook-secret')
            && str_contains($context['error'], 'hook:'.SecretRedactor::MASK.'@hooks.example.com'));
    }
}
