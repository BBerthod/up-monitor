<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteSeoDailyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-11 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function userWithSite(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $site = Site::factory()->for($team)->create();

        return [$user, $site];
    }

    private function row(Site $site, string $day, string $engine = 'google', int $clicks = 10): SeoDaily
    {
        $factory = SeoDaily::factory();

        return ($engine === 'bing' ? $factory->bing() : $factory)->create([
            'site_id' => $site->id,
            'day' => $day,
            'clicks' => $clicks,
            'impressions' => 100,
            'ctr' => 0.1,
        ]);
    }

    public function test_requires_authentication(): void
    {
        $site = Site::factory()->create();

        $this->getJson(route('api.sites.seo-daily.index', $site))->assertUnauthorized();
    }

    public function test_defaults_to_both_engines_over_the_last_90_days_sorted_by_day(): void
    {
        [$user, $site] = $this->userWithSite();
        $this->row($site, '2026-11-05', 'bing');
        $this->row($site, '2026-11-05', 'google');
        $this->row($site, '2026-11-01', 'google');
        $this->row($site, '2026-08-14', 'google');  // first day of the 90-day window
        $this->row($site, '2026-08-13', 'google');  // one day before: out
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.sites.seo-daily.index', $site));

        $response->assertOk();
        $this->assertSame(
            [['2026-08-14', 'google'], ['2026-11-01', 'google'], ['2026-11-05', 'bing'], ['2026-11-05', 'google']],
            array_map(fn ($r) => [$r['day'], $r['engine']], $response->json('data')),
        );
        $response->assertJsonStructure(['data' => [['day', 'engine', 'clicks', 'impressions', 'ctr', 'position']]]);
        $this->assertNull($response->json('data.2.position'));
    }

    public function test_filters_by_engine_and_dates(): void
    {
        [$user, $site] = $this->userWithSite();
        $this->row($site, '2026-10-01', 'google');
        $this->row($site, '2026-10-02', 'google');
        $this->row($site, '2026-10-03', 'google');
        $this->row($site, '2026-10-02', 'bing');
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.sites.seo-daily.index', [
            'site' => $site, 'engine' => 'google', 'from' => '2026-10-02', 'to' => '2026-10-03',
        ]));

        $response->assertOk();
        $this->assertSame(['2026-10-02', '2026-10-03'], array_column($response->json('data'), 'day'));
        $this->assertSame(['google', 'google'], array_column($response->json('data'), 'engine'));
    }

    public function test_validates_engine_dates_and_the_500_day_window(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);
        $url = fn (array $q) => route('api.sites.seo-daily.index', ['site' => $site] + $q);

        $this->getJson($url(['engine' => 'yahoo']))->assertJsonValidationErrors('engine');
        $this->getJson($url(['from' => '11/11/2026']))->assertJsonValidationErrors('from');
        $this->getJson($url(['from' => '2026-10-10', 'to' => '2026-10-01']))->assertJsonValidationErrors('to');
        $this->getJson($url(['from' => '2025-01-01', 'to' => '2026-11-11']))->assertJsonValidationErrors('from');
        $this->getJson($url(['from' => '2024-01-01']))->assertJsonValidationErrors('from');

        // 500 days, bounds included, is the widest accepted window.
        $this->getJson($url(['from' => '2025-06-30', 'to' => '2026-11-11']))->assertOk();
    }

    public function test_another_teams_site_is_not_reachable(): void
    {
        [$user] = $this->userWithSite();
        $foreign = Site::factory()->create();
        $this->row($foreign, '2026-11-01');
        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.sites.seo-daily.index', $foreign))->assertNotFound();
    }
}
