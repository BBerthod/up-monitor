<?php

namespace Tests\Feature\Security;

use App\Models\PushSubscription;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A push endpoint names a browser, and is stored once. Saving it used to hand
 * it to whoever sent it: knowing another account's endpoint URL was enough to
 * take its alerts over. Another account now takes an endpoint over only when it
 * sends the subscription's own keys, which only that browser holds — the case
 * of one browser shared by two accounts.
 */
class PushSubscriptionOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://push.example.com/subscription-1';

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);

        $this->owner = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->other = User::factory()->create(['team_id' => Team::factory()->create()->id]);

        PushSubscription::create([
            'user_id' => $this->owner->id,
            'endpoint' => self::ENDPOINT,
            'p256dh' => 'owner-p256dh',
            'auth' => 'owner-auth',
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(string $p256dh, string $auth): array
    {
        return ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => $p256dh, 'auth' => $auth]];
    }

    public function test_another_account_cannot_take_an_endpoint_over_with_its_own_keys(): void
    {
        $this->actingAs($this->other)
            ->postJson(route('push-subscriptions.store'), $this->payload('other-p256dh', 'other-auth'))
            ->assertStatus(409);

        $this->assertDatabaseHas('push_subscriptions', [
            'endpoint' => self::ENDPOINT,
            'user_id' => $this->owner->id,
            'p256dh' => 'owner-p256dh',
            'auth' => 'owner-auth',
        ]);
    }

    public function test_another_account_cannot_take_an_endpoint_over_with_only_one_of_its_keys(): void
    {
        $this->actingAs($this->other)
            ->postJson(route('push-subscriptions.store'), $this->payload('owner-p256dh', 'other-auth'))
            ->assertStatus(409);

        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'user_id' => $this->owner->id]);
    }

    public function test_the_same_browser_moves_to_the_account_now_using_it(): void
    {
        $this->actingAs($this->other)
            ->postJson(route('push-subscriptions.store'), $this->payload('owner-p256dh', 'owner-auth'))
            ->assertCreated();

        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'user_id' => $this->other->id]);
        $this->assertDatabaseCount('push_subscriptions', 1);
    }

    public function test_the_owner_can_still_renew_its_keys(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('push-subscriptions.store'), $this->payload('new-p256dh', 'new-auth'))
            ->assertCreated();

        $this->assertDatabaseHas('push_subscriptions', [
            'endpoint' => self::ENDPOINT,
            'user_id' => $this->owner->id,
            'p256dh' => 'new-p256dh',
            'auth' => 'new-auth',
        ]);
    }

    public function test_another_account_cannot_remove_the_subscription(): void
    {
        $this->actingAs($this->other)
            ->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => self::ENDPOINT])
            ->assertOk();

        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'user_id' => $this->owner->id]);
    }
}
