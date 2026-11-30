<?php

namespace Tests\Feature\Security;

use App\Jobs\SendIngestNotification;
use App\Models\IngestSource;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IngestSourceChannelScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private NotificationChannel $ownChannel;

    private NotificationChannel $foreignChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $team->id]);
        $this->ownChannel = NotificationChannel::factory()->create(['team_id' => $team->id]);
        $this->foreignChannel = NotificationChannel::factory()->create([
            'team_id' => Team::factory()->create()->id,
        ]);
    }

    private function ownSource(): IngestSource
    {
        return IngestSource::factory()->for($this->user->team)->create();
    }

    public function test_web_store_rejects_channel_of_another_team(): void
    {
        $response = $this->actingAs($this->user)->post(route('sources.store'), [
            'name' => 'Cross team',
            'notification_channel_ids' => [$this->foreignChannel->id],
        ]);

        $response->assertSessionHasErrors('notification_channel_ids.0');
        $this->assertDatabaseCount('ingest_source_notification_channel', 0);
        $this->assertDatabaseCount('ingest_sources', 0);
    }

    public function test_web_store_accepts_channel_of_own_team(): void
    {
        $response = $this->actingAs($this->user)->post(route('sources.store'), [
            'name' => 'Own team',
            'notification_channel_ids' => [$this->ownChannel->id],
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ingest_source_notification_channel', [
            'notification_channel_id' => $this->ownChannel->id,
        ]);
    }

    public function test_web_update_rejects_channel_of_another_team(): void
    {
        $source = $this->ownSource();
        $source->notificationChannels()->attach($this->ownChannel->id);

        $response = $this->actingAs($this->user)->put(route('sources.update', $source), [
            'name' => 'Renamed',
            'notification_channel_ids' => [$this->ownChannel->id, $this->foreignChannel->id],
        ]);

        $response->assertSessionHasErrors('notification_channel_ids.1');
        $this->assertSame(
            [$this->ownChannel->id],
            $source->notificationChannels()->pluck('notification_channels.id')->all()
        );
    }

    public function test_api_store_rejects_channel_of_another_team(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson(route('api.ingest-sources.store'), [
            'name' => 'Cross team',
            'notification_channel_ids' => [$this->foreignChannel->id],
        ])->assertStatus(422)->assertJsonValidationErrors('notification_channel_ids.0');

        $this->assertDatabaseCount('ingest_source_notification_channel', 0);
    }

    public function test_api_store_accepts_channel_of_own_team(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson(route('api.ingest-sources.store'), [
            'name' => 'Own team',
            'notification_channel_ids' => [$this->ownChannel->id],
        ])->assertStatus(201);

        $this->assertDatabaseHas('ingest_source_notification_channel', [
            'notification_channel_id' => $this->ownChannel->id,
        ]);
    }

    public function test_api_update_rejects_channel_of_another_team(): void
    {
        $source = $this->ownSource();
        $source->notificationChannels()->attach($this->ownChannel->id);
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson(route('api.ingest-sources.update', $source), [
            'notification_channel_ids' => [$this->foreignChannel->id],
        ])->assertStatus(422)->assertJsonValidationErrors('notification_channel_ids.0');

        $this->assertSame(
            [$this->ownChannel->id],
            $source->notificationChannels()->pluck('notification_channels.id')->all()
        );
    }

    public function test_ingest_only_notifies_channels_of_the_sources_team(): void
    {
        Queue::fake();

        $token = IngestSource::generateToken();
        $source = IngestSource::factory()->for($this->user->team)->create([
            'token' => $token,
            'token_hash' => IngestSource::hashToken($token),
        ]);
        // Cross-team attachment written straight to the database.
        $source->notificationChannels()->attach([$this->ownChannel->id, $this->foreignChannel->id]);

        $this->postJson('/api/ingest', [
            'type' => 'log',
            'level' => 'critical',
            'message' => 'Something broke',
        ], ['Authorization' => "Bearer {$token}"])->assertStatus(201);

        Queue::assertPushed(SendIngestNotification::class, 1);
        Queue::assertPushed(
            SendIngestNotification::class,
            fn (SendIngestNotification $job) => $job->channel->id === $this->ownChannel->id
        );
        Queue::assertNotPushed(
            SendIngestNotification::class,
            fn (SendIngestNotification $job) => $job->channel->id === $this->foreignChannel->id
        );
    }
}
