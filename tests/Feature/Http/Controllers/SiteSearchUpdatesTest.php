<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\SearchEngineUpdate;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SiteSearchUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_limits_google_updates_to_the_selected_calendar_range_including_overlaps(): void
    {
        $this->freezeSecond();
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $site = Site::factory()->for($team)->create();
        $updates = [
            ['overlap', today()->subDays(60), today()->subDays(29)],
            ['ongoing', today()->subDays(40), null],
            ['inside', today()->subDays(10), today()->subDays(5)],
            ['old', today()->subDays(60), today()->subDays(30)->endOfDay()],
            ['future', today()->addDay(), null],
        ];
        foreach ($updates as [$name, $start, $end]) {
            SearchEngineUpdate::create(['engine' => 'google', 'external_id' => $name, 'name' => $name, 'kind' => 'ranking', 'service' => 'search', 'started_at' => $start, 'ended_at' => $end, 'source_url' => 'https://status.search.google.com/']);
        }
        SearchEngineUpdate::create(['engine' => 'bing', 'external_id' => 'bing', 'name' => 'bing', 'kind' => 'ranking', 'service' => 'search', 'started_at' => today(), 'ended_at' => null]);

        $this->actingAs($user)->get(route('sites.show', [$site, 'kpi_days' => 30]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Sites/Show')->has('searchUpdates', 3)
                ->where('searchUpdates.0.name', 'overlap')->where('searchUpdates.1.name', 'ongoing')->where('searchUpdates.2.name', 'inside')
                ->has('searchUpdates.0.kind')->has('searchUpdates.0.started_at')->has('searchUpdates.0.ended_at')->has('searchUpdates.0.source_url'));
        $this->get(route('sites.show', [$site, 'kpi_days' => 90]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('kpiDays', 90)->has('searchUpdates', 4));
    }
}
