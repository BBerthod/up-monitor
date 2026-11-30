<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteKpisApiTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithTeam(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    public function test_requires_authentication(): void
    {
        $site = Site::factory()->create();

        $this->getJson(route('api.sites.kpis', $site))->assertUnauthorized();
    }

    public function test_returns_history_for_own_site(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'primary_domain' => 'example.com', 'domains' => ['example.com']]);
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $site->id, 'source' => KpiSource::GSC->value, 'metric' => 'clicks_28d',
            'value' => 42, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $site->id, 'source' => KpiSource::GSC->value, 'metric' => 'impressions_28d',
            'value' => 4200, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => 'gsc.clicks_28d']));

        $response->assertOk();
        $response->assertJsonPath('data.days', 90);
        $response->assertJsonCount(1, 'data.series');
        $response->assertJsonPath('data.series.0.key', 'gsc.clicks_28d');
        $response->assertJsonPath('data.series.0.period_days', 28);
        $response->assertJsonPath('data.series.0.points.0.value', 42);
    }

    public function test_engagement_rate_series_is_served_by_key_and_without_filter(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'primary_domain' => 'example.com', 'domains' => ['example.com']]);
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $site->id, 'source' => KpiSource::GA4->value, 'metric' => 'engagement_rate_28d',
            'value' => 0.69, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user, ['*']);

        $filtered = $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => 'ga4.engagement_rate_28d']));
        $filtered->assertOk();
        $filtered->assertJsonCount(1, 'data.series');
        $filtered->assertJsonPath('data.series.0.key', 'ga4.engagement_rate_28d');
        $filtered->assertJsonPath('data.series.0.period_days', 28);
        $filtered->assertJsonPath('data.series.0.points.0.value', 0.69);

        $this->getJson(route('api.sites.kpis', $site))
            ->assertJsonPath('data.series.0.key', 'ga4.engagement_rate_28d');
    }

    public function test_shared_hostname_returns_no_series_and_array_metrics_is_422(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $other = Site::factory()->create(['team_id' => $this->createUserWithTeam()->team_id, 'primary_domain' => 'example.com', 'domains' => ['example.com']]);
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $other->id, 'source' => KpiSource::GSC->value, 'metric' => 'clicks_28d',
            'value' => 42, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.sites.kpis', $site))->assertOk()->assertJsonCount(0, 'data.series');
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => ['gsc.clicks_28d']]))
            ->assertUnprocessable()->assertJsonValidationErrors('metrics');
    }

    public function test_other_team_site_is_404(): void
    {
        $site = Site::factory()->create(['team_id' => $this->createUserWithTeam()->team_id]);

        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $this->getJson(route('api.sites.kpis', $site))->assertNotFound();
    }

    public function test_validates_days_and_metrics(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id]);
        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'days' => 0]))->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'days' => 401]))->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'days' => 400]))->assertOk()->assertJsonPath('data.days', 400);
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => 'GSC.clicks']))->assertUnprocessable()->assertJsonValidationErrors('metrics');
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => 'gsc']))->assertUnprocessable()->assertJsonValidationErrors('metrics');
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => 'amazon.earnings_*d']))->assertUnprocessable()->assertJsonValidationErrors('metrics');

        $thirtyOne = implode(',', array_map(fn (int $i) => "gsc.m{$i}", range(1, 31)));
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => $thirtyOne]))->assertUnprocessable()->assertJsonValidationErrors('metrics');

        $thirty = implode(',', array_map(fn (int $i) => "gsc.m{$i}", range(1, 30)));
        $this->getJson(route('api.sites.kpis', ['site' => $site->id, 'metrics' => $thirty]))->assertOk();
    }
}
