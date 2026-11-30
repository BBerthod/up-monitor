<?php

namespace Tests\Feature\Http;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    private const PROXY = '10.0.1.2';

    private const CLOUDFLARE_EDGE = '162.158.1.1';

    private const CLOUDFLARE_EDGE_V6 = '2606:4700::1';

    private const SECRET = 'test-proxy-secret';

    // What a container sharing the proxy's network could send to pick its own IP.
    private const FORGED_HEADERS = [
        'X-Forwarded-For' => self::CLOUDFLARE_EDGE,
        'CF-Connecting-IP' => '198.51.100.7',
        'X-Forwarded-Proto' => 'https',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/client-ip', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->secure(),
            'secret_header' => $request->headers->has('X-Proxy-Secret'),
        ]);
    }

    public function test_forwarded_for_is_trusted_from_a_private_proxy(): void
    {
        $response = $this->probe(self::PROXY, ['X-Forwarded-For' => '203.0.113.9']);

        $this->assertSame('203.0.113.9', $response->json('ip'));
    }

    public function test_cloudflare_connecting_ip_is_used_behind_a_cloudflare_edge(): void
    {
        $response = $this->probe(self::PROXY, [
            'X-Forwarded-For' => self::CLOUDFLARE_EDGE,
            'CF-Connecting-IP' => '198.51.100.7',
        ]);

        $this->assertSame('198.51.100.7', $response->json('ip'));
    }

    public function test_cloudflare_connecting_ip_is_ignored_when_the_sender_is_not_cloudflare(): void
    {
        $response = $this->probe(self::PROXY, [
            'X-Forwarded-For' => '203.0.113.9',
            'CF-Connecting-IP' => '198.51.100.7',
        ]);

        $this->assertSame('203.0.113.9', $response->json('ip'));
    }

    public function test_forwarded_headers_are_ignored_from_an_untrusted_peer(): void
    {
        $response = $this->probe('203.0.113.50', [
            'X-Forwarded-For' => '198.51.100.7',
            'CF-Connecting-IP' => '198.51.100.8',
            'X-Forwarded-Proto' => 'https',
        ]);

        $this->assertSame('203.0.113.50', $response->json('ip'));
        $this->assertFalse($response->json('secure'));
    }

    public function test_the_last_untrusted_hop_of_the_forwarded_chain_wins(): void
    {
        $response = $this->probe(self::PROXY, ['X-Forwarded-For' => '198.51.100.7, 203.0.113.9']);

        $this->assertSame('203.0.113.9', $response->json('ip'));
    }

    public function test_an_invalid_cloudflare_connecting_ip_falls_back_to_the_edge(): void
    {
        $response = $this->probe(self::PROXY, [
            'X-Forwarded-For' => self::CLOUDFLARE_EDGE,
            'CF-Connecting-IP' => 'not-an-ip',
        ]);

        $this->assertSame(self::CLOUDFLARE_EDGE, $response->json('ip'));
    }

    public function test_cloudflare_connecting_ip_is_ignored_when_cloudflare_trust_is_disabled(): void
    {
        config(['trustedproxy.cloudflare.enabled' => false]);

        $response = $this->probe(self::PROXY, [
            'X-Forwarded-For' => self::CLOUDFLARE_EDGE,
            'CF-Connecting-IP' => '198.51.100.7',
        ]);

        $this->assertSame(self::CLOUDFLARE_EDGE, $response->json('ip'));
    }

    public function test_cloudflare_connecting_ip_is_used_behind_an_ipv6_cloudflare_edge(): void
    {
        $response = $this->probe(self::PROXY, [
            'X-Forwarded-For' => self::CLOUDFLARE_EDGE_V6,
            'CF-Connecting-IP' => '2001:db8::7',
        ]);

        $this->assertSame('2001:db8::7', $response->json('ip'));
    }

    public function test_the_auth_limiter_keeps_clients_behind_the_same_proxy_apart(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => Team::factory()->create()->id,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->failedLoginFrom('203.0.113.9')->assertRedirect();
        }

        $this->failedLoginFrom('203.0.113.9')->assertStatus(429);
        $this->failedLoginFrom('203.0.113.10')->assertRedirect();
    }

    public function test_forwarded_headers_are_trusted_with_the_proxy_secret(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe(self::PROXY, [
            'X-Proxy-Secret' => self::SECRET,
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
        ]);

        $this->assertSame('203.0.113.9', $response->json('ip'));
        $this->assertTrue($response->json('secure'));
    }

    public function test_cloudflare_connecting_ip_is_used_with_the_proxy_secret(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe(self::PROXY, [
            'X-Proxy-Secret' => self::SECRET,
            'X-Forwarded-For' => self::CLOUDFLARE_EDGE,
            'CF-Connecting-IP' => '198.51.100.7',
        ]);

        $this->assertSame('198.51.100.7', $response->json('ip'));
    }

    public function test_forwarded_headers_are_ignored_from_a_private_peer_without_the_secret(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe(self::PROXY, self::FORGED_HEADERS);

        $this->assertSame(self::PROXY, $response->json('ip'));
        $this->assertFalse($response->json('secure'));
    }

    public function test_forwarded_headers_are_ignored_from_a_private_peer_with_a_wrong_secret(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe(self::PROXY, ['X-Proxy-Secret' => 'wrong-secret'] + self::FORGED_HEADERS);

        $this->assertSame(self::PROXY, $response->json('ip'));
        $this->assertFalse($response->json('secure'));
    }

    public function test_the_secret_does_not_make_a_public_peer_trusted(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe('203.0.113.50', ['X-Proxy-Secret' => self::SECRET] + self::FORGED_HEADERS);

        $this->assertSame('203.0.113.50', $response->json('ip'));
        $this->assertFalse($response->json('secure'));
    }

    public function test_the_secret_header_is_stripped_when_a_secret_is_configured(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $response = $this->probe(self::PROXY, ['X-Proxy-Secret' => self::SECRET]);

        $this->assertFalse($response->json('secret_header'));
    }

    public function test_the_secret_header_is_stripped_when_no_secret_is_configured(): void
    {
        $response = $this->probe(self::PROXY, ['X-Proxy-Secret' => self::SECRET]);

        $this->assertFalse($response->json('secret_header'));
    }

    public function test_a_refused_request_does_not_inherit_trust_from_an_accepted_one(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        $accepted = $this->probe(self::PROXY, ['X-Proxy-Secret' => self::SECRET] + self::FORGED_HEADERS);
        // Explicit http: the test client would otherwise reuse the accepted request's https scheme.
        $refused = $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->withHeaders(self::FORGED_HEADERS)
            ->get('http://localhost/_test/client-ip')
            ->assertOk();

        $this->assertSame('198.51.100.7', $accepted->json('ip'));
        $this->assertTrue($accepted->json('secure'));
        $this->assertSame(self::PROXY, $refused->json('ip'));
        $this->assertFalse($refused->json('secure'));
    }

    public function test_the_auth_limiter_ignores_forged_clients_without_the_secret(): void
    {
        config(['trustedproxy.secret' => self::SECRET]);

        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => Team::factory()->create()->id,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->failedLoginFrom('203.0.113.9')->assertRedirect();
        }

        $this->failedLoginFrom('203.0.113.10')->assertStatus(429);
    }

    private function probe(string $peer, array $headers): TestResponse
    {
        return $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => $peer])
            ->withHeaders($headers)
            ->get('/_test/client-ip')
            ->assertOk();
    }

    private function failedLoginFrom(string $client): TestResponse
    {
        return $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->withHeaders(['X-Forwarded-For' => $client])
            ->post('/login', ['email' => 'test@example.com', 'password' => 'wrong-password']);
    }
}
