<?php

namespace Tests\Feature\Security;

use App\Models\Monitor;
use App\Models\Team;
use App\Models\User;
use App\Services\KpiCollector;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitorUrlSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    public function test_ttfb_collection_never_contacts_an_internal_url(): void
    {
        $reached = false;
        Http::fake(function () use (&$reached) {
            $reached = true;

            return Http::response('ok');
        });

        $monitor = Monitor::factory()->for(Team::factory()->create())->create([
            'url' => 'http://169.254.169.254/latest/meta-data/',
            'is_active' => true,
        ]);

        $this->assertSame([], app(KpiCollector::class)->collectForMonitor($monitor));
        $this->assertFalse($reached);
    }

    public function test_ttfb_collection_does_not_follow_a_redirect_to_an_internal_url(): void
    {
        $hits = [];
        Http::fake(function ($request) use (&$hits) {
            $hits[] = $request->url();

            return str_contains($request->url(), 'example.com')
                ? Http::response('', 302, ['Location' => 'http://[::ffff:10.0.0.5]/admin'])
                : Http::response('internal');
        });

        $monitor = Monitor::factory()->for(Team::factory()->create())->create([
            'url' => 'https://example.com/',
            'is_active' => true,
        ]);

        app(KpiCollector::class)->collectForMonitor($monitor);

        $this->assertNotEmpty($hits);
        $this->assertSame(['https://example.com/'], array_values(array_unique($hits)));
    }

    public function test_api_store_rejects_an_internal_monitor_url(): void
    {
        Sanctum::actingAs($this->user(), ['*']);

        $this->postJson('/api/monitors', [
            'name' => 'Metadata',
            'type' => 'http',
            'url' => 'http://169.254.169.254/latest/meta-data/',
            'method' => 'GET',
            'expected_status_code' => 200,
            'interval' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    public function test_api_update_rejects_an_internal_monitor_url(): void
    {
        $user = $this->user();
        $monitor = Monitor::factory()->for($user->team)->create(['url' => 'https://example.com/']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson("/api/monitors/{$monitor->id}", ['url' => 'http://[::ffff:127.0.0.1]:6379/'])
            ->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    public function test_unresolvable_hostname_is_still_accepted(): void
    {
        // A monitor must be creatable for a host whose DNS is currently down.
        UrlSafetyValidator::setResolver(fn () => []);
        Sanctum::actingAs($this->user(), ['*']);

        $this->postJson('/api/monitors', [
            'name' => 'Down DNS',
            'type' => 'http',
            'url' => 'https://not-yet-resolvable.example/',
            'method' => 'GET',
            'expected_status_code' => 200,
            'interval' => 5,
        ])->assertCreated();
    }
}
