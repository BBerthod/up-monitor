<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PageRevenueApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function userWithSite(): array
    {
        $site = Site::factory()->create();

        return [User::factory()->create(['team_id' => $site->team_id]), $site];
    }

    public function test_authentication_ability_and_team_are_required(): void
    {
        [$user, $site] = $this->userWithSite();
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs($user, ['sites:read']);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($user, ['seo:read']);
        $foreign = Site::factory()->create();
        $this->getJson("/api/sites/{$foreign->id}/page-revenue")->assertNotFound();
    }

    public function test_it_aggregates_the_window_sorts_by_combined_revenue_and_limits_pages(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/winner', 'day' => now()->subDay(), 'total_revenue' => 1, 'ad_revenue' => 50]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/winner', 'day' => now()->subDays(2), 'sessions' => 3, 'key_events' => 1, 'total_revenue' => 2, 'ad_revenue' => 4]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/second', 'total_revenue' => 40, 'ad_revenue' => 0]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/old', 'day' => now()->subDays(30), 'total_revenue' => 1000]);
        PageRevenueDaily::factory()->create(['total_revenue' => 9999]);
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url.'?limit=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.page_path', '/winner')->assertJsonPath('data.0.sessions', 13)
            ->assertJsonPath('data.0.key_events', 3)->assertJsonPath('data.0.total_revenue', '3.0000')
            ->assertJsonPath('data.0.ad_revenue', '54.0000')->assertJsonPath('data.0.currency', 'EUR');
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.page_path', '/second');
        $from = now()->subDays(2)->toDateString();
        $this->getJson($url."?from={$from}&to={$from}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sessions', 3);
    }

    public function test_default_limit_empty_results_and_validation(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url)->assertOk()->assertExactJson(['data' => []]);
        foreach (['limit=0', 'limit=501', 'limit=x', 'from=bad', 'to=bad', 'from=2099-01-01'] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
        $this->getJson($url.'?from='.now()->subDays(399)->toDateString())->assertOk();
        $this->getJson($url.'?from='.now()->subDays(400)->toDateString())->assertUnprocessable();
        for ($i = 0; $i < 101; $i++) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => '/page-'.$i]);
        }
        $this->getJson($url)->assertOk()->assertJsonCount(100, 'data');
        $this->getJson($url.'?limit=500')->assertOk()->assertJsonCount(101, 'data');
    }
}
