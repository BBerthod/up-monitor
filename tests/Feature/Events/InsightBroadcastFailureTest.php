<?php

namespace Tests\Feature\Events;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Team;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class InsightBroadcastFailureTest extends TestCase
{
    use RefreshDatabase;

    private function failBroadcast(): void
    {
        $broadcaster = Mockery::mock(BroadcastFactory::class);
        $broadcaster->shouldReceive('event')->andThrow(new RuntimeException('Reverb unreachable'));

        $this->app->instance(BroadcastFactory::class, $broadcaster);
    }

    public function test_insight_is_persisted_when_the_broadcaster_throws_on_create(): void
    {
        $this->failBroadcast();

        $team = Team::factory()->create();

        $insight = DB::transaction(function () use ($team) {
            return Insight::factory()->create([
                'team_id' => $team->id,
                'site' => 'example.com',
                'type' => InsightType::SSL_EXPIRY->value,
                'severity' => InsightSeverity::WARNING->value,
            ]);
        });

        $this->assertDatabaseHas('insights', [
            'id' => $insight->id,
            'site' => 'example.com',
            'team_id' => $team->id,
        ]);
    }

    public function test_insight_is_acknowledged_when_the_broadcaster_throws_on_update(): void
    {
        $team = Team::factory()->create();
        $insight = Insight::factory()->create([
            'team_id' => $team->id,
            'site' => 'example.com',
            'acknowledged_at' => null,
        ]);

        $this->failBroadcast();

        DB::transaction(function () use ($insight): void {
            $insight->acknowledge();
        });

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }
}
