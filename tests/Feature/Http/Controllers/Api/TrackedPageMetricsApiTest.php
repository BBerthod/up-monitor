<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\UrlBacklinkSnapshot;
use App\Models\UrlCruxSnapshot;
use App\Models\UrlIndexState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrackedPageMetricsApiTest extends TestCase
{
    use RefreshDatabase;

    private const STORES = [
        'index-states' => [UrlIndexState::class, 'inspected_at'],
        'url-crux' => [UrlCruxSnapshot::class, 'captured_at'],
        'backlinks' => [UrlBacklinkSnapshot::class, 'captured_at'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_all_routes_require_authentication_and_seo_read(): void
    {
        $site = Site::factory()->create();
        foreach (self::STORES as $route => $store) {
            $this->getJson("/api/sites/{$site->id}/{$route}")->assertUnauthorized();
        }
        Sanctum::actingAs(User::factory()->create(['team_id' => $site->team_id]), ['sites:read']);
        foreach (self::STORES as $route => $store) {
            $this->getJson("/api/sites/{$site->id}/{$route}")->assertForbidden();
        }
    }

    public function test_another_teams_site_is_refused_on_all_routes(): void
    {
        $foreign = Site::factory()->create();
        Sanctum::actingAs(User::factory()->create(), ['seo:read']);
        foreach (self::STORES as $route => $store) {
            $this->getJson("/api/sites/{$foreign->id}/{$route}")->assertNotFound();
        }
    }

    public function test_latest_tracked_page_rows_are_selected_in_sql_with_deterministic_ties_and_url_history(): void
    {
        $site = Site::factory()->create();
        $other = Site::factory()->for($site->team)->create();
        $a = 'https://example.com/a';
        $b = 'https://example.com/b';
        foreach ([$a, $b] as $url) {
            TrackedKeyword::factory()->for($site)->create(['target_url' => $url]);
        }
        Sanctum::actingAs(User::factory()->create(['team_id' => $site->team_id]), ['seo:read']);
        foreach (self::STORES as $route => [$model, $timestamp]) {
            $older = $model::factory()->for($site)->create(['url' => $a, $timestamp => now()->subDay()]);
            $tie = $model::factory()->for($site)->create(['url' => $a, $timestamp => now()]);
            // CrUX includes form_factor in its unique key, so ties remain legal.
            if ($model === UrlCruxSnapshot::class) {
                $tie->update(['form_factor' => 'DESKTOP']);
                $latest = $model::factory()->for($site)->create(['url' => $a, $timestamp => now()]);
            } else {
                $latest = $tie;
            }
            $second = $model::factory()->for($site)->create(['url' => $b, $timestamp => now()->subHours(2)]);
            $model::factory()->for($site)->create(['url' => 'https://example.com/removed']);
            $model::factory()->for($other)->create(['url' => $a]);
            $base = "/api/sites/{$site->id}/{$route}";

            $response = $this->getJson($base)->assertOk()->assertJsonPath('total', 2);
            $this->assertSame([$latest->id, $second->id], array_column($response->json('data'), 'id'));
            $this->getJson($base.'?latest=1')->assertOk()->assertJsonPath('total', 2);
            $this->getJson($base.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $second->id)->assertJsonPath('total', 2);
            $history = $this->getJson($base.'?'.http_build_query(['url' => 'http://EXAMPLE.com/a#fragment', 'latest' => 1]))->assertOk();
            $expected = $model === UrlCruxSnapshot::class ? [$latest->id, $tie->id, $older->id] : [$latest->id, $older->id];
            $this->assertSame($expected, array_column($history->json('data'), 'id'));
            $this->getJson($base.'?'.http_build_query(['url' => 'https://example.com/removed']))->assertOk()->assertJsonPath('total', 1);
        }
    }

    public function test_all_routes_validate_url_and_pagination_and_handle_empty_sites(): void
    {
        $site = Site::factory()->create();
        Sanctum::actingAs(User::factory()->create(['team_id' => $site->team_id]), ['seo:read']);
        foreach (self::STORES as $route => $store) {
            $base = "/api/sites/{$site->id}/{$route}";
            $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($base.'?per_page=100')->assertOk();
            $this->getJson($base.'?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
            $this->getJson($base.'?url=bad')->assertUnprocessable()->assertJsonValidationErrors('url');
            $this->getJson($base.'?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        }
    }
}
