<?php

namespace Tests\Feature\Services;

use App\Models\AdSenseOAuthConnection;
use App\Models\Team;
use App\Services\AdSenseOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Access tokens minted from the stored refresh token.
 */
class AdSenseOAuthServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.adsense.oauth_client_id' => 'client-123.apps.googleusercontent.com',
            'services.adsense.oauth_client_secret' => 'test-client-secret',
        ]);
    }

    private function connection(array $attributes = []): AdSenseOAuthConnection
    {
        return AdSenseOAuthConnection::create(array_merge([
            'team_id' => Team::factory()->create()->id,
            'refresh_token' => 'stored-refresh',
            'connected_at' => now(),
        ], $attributes));
    }

    public function test_refreshes_and_caches_the_access_token(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh-token', 'expires_in' => 3599])]);
        $connection = $this->connection(['last_error' => 'old transient error', 'last_error_at' => now()]);
        $service = app(AdSenseOAuthService::class);

        $this->assertSame('fresh-token', $service->accessTokenForTeam($connection->team_id));
        $this->assertSame('fresh-token', $service->accessTokenForTeam($connection->team_id));

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'stored-refresh'
            && $request['client_secret'] === 'test-client-secret');

        $connection->refresh();
        $this->assertNotNull($connection->last_refreshed_at);
        $this->assertNull($connection->last_error);

        // The cached copy is encrypted.
        $cached = Cache::get("adsense-oauth:access-token:{$connection->team_id}");
        $this->assertIsString($cached);
        $this->assertStringNotContainsString('fresh-token', $cached);
    }

    public function test_cached_token_expires_before_google_expiry(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::sequence()
            ->push(['access_token' => 'first', 'expires_in' => 3599])
            ->push(['access_token' => 'second', 'expires_in' => 3599])]);
        $connection = $this->connection();
        $service = app(AdSenseOAuthService::class);

        $this->assertSame('first', $service->accessTokenForTeam($connection->team_id));
        $this->travel(56)->minutes();
        $this->assertSame('second', $service->accessTokenForTeam($connection->team_id));
    }

    public function test_invalid_grant_marks_the_connection_in_error_and_stops_retrying(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);
        $connection = $this->connection();
        $service = app(AdSenseOAuthService::class);

        $this->assertNull($service->accessTokenForTeam($connection->team_id));
        $this->assertNull($service->accessTokenForTeam($connection->team_id));

        Http::assertSentCount(1);
        $connection->refresh();
        $this->assertSame('error', $connection->status);
        $this->assertStringContainsString('invalid_grant', $connection->last_error);
        $this->assertNotNull($connection->last_error_at);
    }

    public function test_transient_failure_is_recorded_and_backs_off(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'internal_failure'], 503)]);
        $connection = $this->connection();
        $service = app(AdSenseOAuthService::class);

        $this->assertNull($service->accessTokenForTeam($connection->team_id));
        $this->assertNull($service->accessTokenForTeam($connection->team_id));

        Http::assertSentCount(1);
        $connection->refresh();
        $this->assertSame('active', $connection->status);
        $this->assertSame('Access token refresh failed (HTTP 503, internal_failure).', $connection->last_error);
    }

    public function test_no_connection_or_no_client_means_no_token(): void
    {
        Http::fake();
        $service = app(AdSenseOAuthService::class);

        $this->assertNull($service->accessTokenForTeam(null));
        $this->assertNull($service->accessTokenForTeam(Team::factory()->create()->id));

        $connection = $this->connection();
        config(['services.adsense.oauth_client_secret' => null]);
        $this->assertNull($service->accessTokenForTeam($connection->team_id));

        Http::assertNothingSent();
    }

    public function test_connection_in_error_is_not_used(): void
    {
        Http::fake();
        $connection = $this->connection(['status' => 'error']);

        $this->assertNull(app(AdSenseOAuthService::class)->accessTokenForTeam($connection->team_id));

        Http::assertNothingSent();
    }

    public function test_undecryptable_token_marks_the_connection_in_error_without_throwing(): void
    {
        Http::fake();
        $connection = $this->connection();
        DB::table('adsense_oauth_connections')->where('id', $connection->id)->update(['refresh_token' => 'not-a-ciphertext']);

        $this->assertNull(app(AdSenseOAuthService::class)->accessTokenForTeam($connection->team_id));

        Http::assertNothingSent();
        $this->assertSame('error', $connection->fresh()->status);
    }
}
