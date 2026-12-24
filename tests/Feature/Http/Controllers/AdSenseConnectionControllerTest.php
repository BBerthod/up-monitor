<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AdSenseOAuthConnection;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * OAuth 2.0 web-server flow that connects a team to its AdSense account.
 * Google is faked: no request leaves the test.
 */
class AdSenseConnectionControllerTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'client-123.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.adsense.oauth_client_id' => self::CLIENT_ID,
            'services.adsense.oauth_client_secret' => 'test-client-secret',
            'services.adsense.oauth_redirect_uri' => 'https://up.example.com/admin/adsense/callback',
            'services.adsense.account_id' => null,
        ]);
    }

    private function createUser(UserRole $role = UserRole::ADMIN, ?Team $team = null): User
    {
        $team ??= Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $user->role = $role;
        $user->save();

        return $user->fresh();
    }

    private function idToken(array $claims): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256']).'.'.$encode($claims).'.signature';
    }

    private function tokenResponse(array $overrides = []): array
    {
        return array_merge([
            'access_token' => 'access-from-code',
            'refresh_token' => 'refresh-from-code',
            'expires_in' => 3599,
            'scope' => 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/adsense.readonly',
            'token_type' => 'Bearer',
            'id_token' => $this->idToken([
                'iss' => 'https://accounts.google.com',
                'aud' => self::CLIENT_ID,
                'email' => 'publisher@example.com',
                'email_verified' => true,
            ]),
        ], $overrides);
    }

    /** Starts the flow and returns the state Up put in the session. */
    private function startFlow(User $admin): string
    {
        $this->actingAs($admin)->post(route('admin.adsense.connect'))->assertRedirect();

        return session('adsense_oauth_state')['value'];
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.adsense.show'))->assertRedirect(route('login'));
        $this->get(route('admin.adsense.callback'))->assertRedirect(route('login'));
    }

    public function test_member_is_refused_everywhere(): void
    {
        Http::fake();
        $member = $this->createUser(UserRole::MEMBER);

        $this->actingAs($member)->get(route('admin.adsense.show'))->assertForbidden();
        $this->actingAs($member)->post(route('admin.adsense.connect'))->assertForbidden();
        $this->actingAs($member)->get(route('admin.adsense.callback', ['state' => 'x', 'code' => 'y']))->assertForbidden();
        $this->actingAs($member)->delete(route('admin.adsense.destroy'))->assertForbidden();

        Http::assertNothingSent();
        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_connect_redirects_to_google_with_offline_consent_and_state(): void
    {
        $admin = $this->createUser();

        $response = $this->actingAs($admin)->post(route('admin.adsense.connect'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame('https://up.example.com/admin/adsense/callback', $query['redirect_uri']);
        $this->assertSame('code', $query['response_type']);
        $this->assertContains('https://www.googleapis.com/auth/adsense.readonly', explode(' ', $query['scope']));
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertSame(session('adsense_oauth_state')['value'], $query['state']);
        $this->assertSame(64, strlen($query['state']));
    }

    public function test_inertia_connect_gets_an_external_location(): void
    {
        $admin = $this->createUser();

        $this->actingAs($admin)
            ->post(route('admin.adsense.connect'), [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');
    }

    public function test_connect_without_client_configuration_is_refused(): void
    {
        config(['services.adsense.oauth_client_id' => null]);
        $admin = $this->createUser();

        $this->actingAs($admin)->post(route('admin.adsense.connect'))
            ->assertRedirect(route('admin.adsense.show'))
            ->assertSessionHas('error');

        $this->assertNull(session('adsense_oauth_state'));
    }

    public function test_callback_with_invalid_state_is_refused_without_exchanging_the_code(): void
    {
        Http::fake();
        $admin = $this->createUser();
        $this->startFlow($admin);

        $this->actingAs($admin)
            ->get(route('admin.adsense.callback', ['state' => str_repeat('a', 64), 'code' => 'code-1']))
            ->assertRedirect(route('admin.adsense.show'))
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_callback_without_a_started_flow_is_refused(): void
    {
        Http::fake();
        $admin = $this->createUser();

        $this->actingAs($admin)
            ->get(route('admin.adsense.callback', ['state' => 'whatever', 'code' => 'code-1']))
            ->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_expired_state_is_refused(): void
    {
        Http::fake();
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->travel(11)->minutes();

        $this->actingAs($admin)
            ->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_callback_exchanges_the_code_and_stores_the_refresh_token_encrypted(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse())]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)
            ->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertRedirect(route('admin.adsense.show'))
            ->assertSessionHas('success', 'AdSense connected as publisher@example.com.');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'code-1'
            && $request['client_id'] === self::CLIENT_ID
            && $request['client_secret'] === 'test-client-secret'
            && $request['redirect_uri'] === 'https://up.example.com/admin/adsense/callback');

        $connection = AdSenseOAuthConnection::sole();
        $this->assertSame($admin->team_id, $connection->team_id);
        $this->assertSame($admin->id, $connection->connected_by);
        $this->assertSame('publisher@example.com', $connection->google_email);
        $this->assertSame('active', $connection->status);
        $this->assertNotNull($connection->connected_at);
        $this->assertSame('refresh-from-code', $connection->refresh_token);

        $raw = DB::table('adsense_oauth_connections')->value('refresh_token');
        $this->assertStringNotContainsString('refresh-from-code', $raw);
        $this->assertSame('refresh-from-code', Crypt::decryptString($raw));
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
    }

    public function test_state_cannot_be_replayed(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse())]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('success');
        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-2']))
            ->assertSessionHas('error');

        Http::assertSentCount(1);
    }

    public function test_state_of_another_admin_is_refused(): void
    {
        Http::fake();
        $first = $this->createUser();
        $state = $this->startFlow($first);
        $other = $this->createUser();

        $this->actingAs($other)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_access_denied_by_the_user_stores_nothing(): void
    {
        Http::fake();
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)
            ->get(route('admin.adsense.callback', ['state' => $state, 'error' => 'access_denied']))
            ->assertSessionHas('error', 'Google did not grant access (access_denied).');

        Http::assertNothingSent();
        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_grant_without_the_adsense_scope_is_refused(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse(['scope' => 'openid email']))]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_grant_without_refresh_token_is_refused(): void
    {
        $token = $this->tokenResponse();
        unset($token['refresh_token']);
        Http::fake(['oauth2.googleapis.com/token' => Http::response($token)]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_identity_token_for_another_client_is_refused(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse([
            'id_token' => $this->idToken(['iss' => 'https://accounts.google.com', 'aud' => 'someone-else', 'email' => 'x@example.com']),
        ]))]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_code_refused_by_google_is_reported_without_the_body(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response([
            'error' => 'invalid_grant',
            'error_description' => 'Bad Request',
        ], 400)]);
        $admin = $this->createUser();
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']))
            ->assertSessionHas('error', 'Google refused the authorization code (HTTP 400, invalid_grant).');

        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_reconnecting_replaces_the_team_connection(): void
    {
        $admin = $this->createUser();
        AdSenseOAuthConnection::create([
            'team_id' => $admin->team_id,
            'refresh_token' => 'old-refresh',
            'status' => 'error',
            'last_error' => 'invalid_grant',
            'connected_at' => now()->subMonth(),
        ]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response($this->tokenResponse())]);
        $state = $this->startFlow($admin);

        $this->actingAs($admin)->get(route('admin.adsense.callback', ['state' => $state, 'code' => 'code-1']));

        $connection = AdSenseOAuthConnection::sole();
        $this->assertSame('active', $connection->status);
        $this->assertNull($connection->last_error);
        $this->assertSame('refresh-from-code', $connection->refresh_token);
    }

    public function test_disconnect_revokes_and_deletes_the_connection(): void
    {
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response([], 200)]);
        $admin = $this->createUser();
        AdSenseOAuthConnection::create([
            'team_id' => $admin->team_id,
            'refresh_token' => 'refresh-to-revoke',
            'connected_at' => now(),
        ]);

        $this->actingAs($admin)->delete(route('admin.adsense.destroy'))
            ->assertRedirect(route('admin.adsense.show'))
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://oauth2.googleapis.com/revoke'
            && $request['token'] === 'refresh-to-revoke');
        $this->assertDatabaseCount('adsense_oauth_connections', 0);
    }

    public function test_disconnect_only_touches_the_admin_team(): void
    {
        Http::fake();
        $admin = $this->createUser();
        $otherTeam = Team::factory()->create();
        AdSenseOAuthConnection::create(['team_id' => $otherTeam->id, 'refresh_token' => 'r', 'connected_at' => now()]);

        $this->actingAs($admin)->delete(route('admin.adsense.destroy'))->assertSessionHas('warning');

        $this->assertDatabaseCount('adsense_oauth_connections', 1);
    }

    public function test_page_shows_status_and_proposes_accounts_when_none_is_configured(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh', 'expires_in' => 3599]),
            'adsense.googleapis.com/v2/accounts*' => Http::response(['accounts' => [
                ['name' => 'accounts/pub-1111111111111111', 'displayName' => 'Main', 'state' => 'READY'],
            ]]),
        ]);
        $admin = $this->createUser();
        AdSenseOAuthConnection::create([
            'team_id' => $admin->team_id,
            'connected_by' => $admin->id,
            'google_email' => 'publisher@example.com',
            'refresh_token' => 'secret-refresh',
            'connected_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.adsense.show'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/AdSense/Index')
            ->where('configured', true)
            ->where('connection.status', 'active')
            ->where('connection.google_email', 'publisher@example.com')
            ->where('accountId', null)
            ->where('accountCheck', null)
            ->where('accounts.0.id', 'pub-1111111111111111')
            ->where('accounts.0.display_name', 'Main'));
        $this->assertStringNotContainsString('secret-refresh', $response->getContent());
        Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'https://adsense.googleapis.com/v2/accounts')
            && $request->hasHeader('Authorization', 'Bearer fresh'));
    }

    public function test_page_checks_the_configured_account(): void
    {
        config(['services.adsense.account_id' => 'pub-2222222222222222']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh', 'expires_in' => 3599]),
            'adsense.googleapis.com/v2/accounts*' => Http::response(['accounts' => [
                ['name' => 'accounts/pub-1111111111111111'],
            ]]),
        ]);
        $admin = $this->createUser();
        AdSenseOAuthConnection::create(['team_id' => $admin->team_id, 'refresh_token' => 'r', 'connected_at' => now()]);

        $this->actingAs($admin)->get(route('admin.adsense.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('accountId', 'pub-2222222222222222')
                ->where('accountCheck', 'missing'));

        config(['services.adsense.account_id' => 'pub-1111111111111111']);

        $this->actingAs($admin)->get(route('admin.adsense.show'))
            ->assertInertia(fn (Assert $page) => $page->where('accountCheck', 'found'));
    }

    public function test_page_without_connection_lists_nothing(): void
    {
        Http::fake();
        $admin = $this->createUser();

        $this->actingAs($admin)->get(route('admin.adsense.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('connection', null)
                ->where('accounts', null)
                ->where('redirectUri', 'https://up.example.com/admin/adsense/callback'));

        Http::assertNothingSent();
    }
}
