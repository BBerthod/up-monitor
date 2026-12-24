<?php

namespace Tests\Feature\Services;

use App\Models\SearchEngineUpdate;
use App\Models\Team;
use App\Services\WhatChangedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatChangedGoogleUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_known_updates_overlap_either_compared_week_including_the_boundaries(): void
    {
        $this->freezeSecond();
        $team = Team::factory()->create();
        $ongoing = SearchEngineUpdate::factory()->create(['started_at' => now()->subDays(30)]);
        $endingAtStart = SearchEngineUpdate::factory()->create([
            'started_at' => now()->subDays(20), 'ended_at' => now()->subDays(14),
        ]);
        $startingAtEnd = SearchEngineUpdate::factory()->create(['started_at' => now()]);
        SearchEngineUpdate::factory()->create(['started_at' => now()->addSecond()]);
        SearchEngineUpdate::factory()->create([
            'started_at' => now()->subDays(30), 'ended_at' => now()->subDays(14)->subSecond(),
        ]);
        SearchEngineUpdate::factory()->create(['engine' => 'bing']);

        $result = app(WhatChangedService::class)->forTeam($team);
        $this->assertCount(3, $result['known_google_updates']);
        $this->assertSame([
            $startingAtEnd->fresh()->started_at->toIso8601String(),
            $endingAtStart->fresh()->started_at->toIso8601String(),
            $ongoing->fresh()->started_at->toIso8601String(),
        ], array_column($result['known_google_updates'], 'started_at'));
        $this->assertSame($endingAtStart->fresh()->ended_at->toIso8601String(), $result['known_google_updates'][1]['ended_at']);
        $this->assertSame($ongoing->name, $result['known_google_updates'][2]['name']);
        $this->assertSame($ongoing->source_url, $result['known_google_updates'][2]['source_url']);
        $this->assertNull($result['known_google_updates'][2]['ended_at']);
        $this->assertArrayHasKey('core_update_suspected', $result);
    }

    public function test_no_overlap_returns_an_empty_list(): void
    {
        $this->freezeSecond();
        SearchEngineUpdate::factory()->create([
            'started_at' => now()->subDays(30), 'ended_at' => now()->subDays(15),
        ]);
        $this->assertSame([], app(WhatChangedService::class)->forTeam(Team::factory()->create())['known_google_updates']);
    }
}
