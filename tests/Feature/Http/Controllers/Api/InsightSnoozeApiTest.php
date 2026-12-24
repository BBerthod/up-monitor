<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Insight;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InsightSnoozeApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Insight $insight;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-01 12:00:00');
        $team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $team->id]);
        $this->insight = Insight::factory()->unacknowledged()->create(['team_id' => $team->id]);
    }

    public function test_snooze_stores_the_instant_and_returns_the_insight(): void
    {
        Sanctum::actingAs($this->user, ['insights:write']);

        $this->postJson("/api/insights/{$this->insight->id}/snooze", ['until' => '2027-01-10T10:00:00+02:00'])
            ->assertOk()
            ->assertJsonPath('id', $this->insight->id)
            ->assertJsonPath('snoozed_until', '2027-01-10T08:00:00+00:00');

        $this->assertSame('2027-01-10 08:00:00', $this->insight->fresh()->snoozed_until->toDateTimeString());
    }

    #[DataProvider('validDates')]
    public function test_snooze_accepts_iso_dates(string $until): void
    {
        Sanctum::actingAs($this->user, ['insights:write']);

        $this->postJson("/api/insights/{$this->insight->id}/snooze", ['until' => $until])->assertOk();
    }

    public static function validDates(): array
    {
        return [
            'date' => ['2027-02-01'],
            'zulu' => ['2027-02-01T08:00:00Z'],
            'javascript' => ['2027-02-01T08:00:00.000Z'],
            'exactly 180 days' => ['2027-06-30T12:00:00+00:00'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function test_snooze_rejects_an_invalid_until(?string $until): void
    {
        Sanctum::actingAs($this->user, ['insights:write']);

        $this->postJson("/api/insights/{$this->insight->id}/snooze", ['until' => $until])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('until');

        $this->assertNull($this->insight->fresh()->snoozed_until);
    }

    public static function invalidDates(): array
    {
        return [
            'missing' => [null],
            'past' => ['2026-12-31T12:00:00+00:00'],
            'beyond 180 days' => ['2027-06-30T12:00:01+00:00'],
            'relative' => ['tomorrow'],
        ];
    }

    public function test_unsnooze_clears_snoozed_until(): void
    {
        Sanctum::actingAs($this->user, ['insights:write']);
        $this->insight->snooze(now()->addDay());

        $this->postJson("/api/insights/{$this->insight->id}/unsnooze")
            ->assertOk()
            ->assertJsonPath('snoozed_until', null);

        $this->assertNull($this->insight->fresh()->snoozed_until);
    }

    public function test_both_routes_require_the_ability(): void
    {
        Sanctum::actingAs($this->user, ['seo:read', 'seo:write', 'keywords:write']);

        $this->postJson("/api/insights/{$this->insight->id}/snooze", ['until' => '2027-02-01'])->assertForbidden();
        $this->postJson("/api/insights/{$this->insight->id}/unsnooze")->assertForbidden();

        $this->assertNull($this->insight->fresh()->snoozed_until);
    }

    public function test_another_teams_insight_is_not_found(): void
    {
        Sanctum::actingAs($this->user, ['insights:write']);
        $foreign = Insight::factory()->unacknowledged()->create(['team_id' => Team::factory()->create()->id]);

        $this->postJson("/api/insights/{$foreign->id}/snooze", ['until' => '2027-02-01'])->assertNotFound();
        $this->postJson("/api/insights/{$foreign->id}/unsnooze")->assertNotFound();

        $this->assertDatabaseHas('insights', ['id' => $foreign->id, 'snoozed_until' => null]);
    }

    public function test_both_routes_require_authentication(): void
    {
        $this->postJson("/api/insights/{$this->insight->id}/snooze", ['until' => '2027-02-01'])->assertUnauthorized();
        $this->postJson("/api/insights/{$this->insight->id}/unsnooze")->assertUnauthorized();
    }
}
