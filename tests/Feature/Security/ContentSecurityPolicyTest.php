<?php

namespace Tests\Feature\Security;

use App\Models\StatusPage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const OBSERVED = 'Content-Security-Policy-Report-Only';

    private const ENFORCED = 'Content-Security-Policy';

    public function test_html_pages_only_observe_the_policy(): void
    {
        $user = User::factory()->for(Team::factory())->create();
        $page = StatusPage::factory()->for(Team::factory())->create();

        foreach (['/', '/login', '/reset-password/some-token', '/status/'.$page->slug] as $url) {
            $this->get($url)->assertOk()->assertHeader(self::OBSERVED)->assertHeaderMissing(self::ENFORCED);
        }

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertHeader(self::OBSERVED)
            ->assertHeaderMissing(self::ENFORCED);
    }

    public function test_the_policy_blocks_only_when_the_setting_is_on(): void
    {
        config(['csp.enforce' => true]);

        $this->get('/login')->assertHeader(self::ENFORCED)->assertHeaderMissing(self::OBSERVED);
    }

    public function test_scripts_are_limited_to_the_app_and_its_nonce(): void
    {
        $policy = $this->directives($this->get('/login'));

        $this->assertMatchesRegularExpression("/^'self' 'nonce-[A-Za-z0-9]{40}'$/", $policy['script-src']);
        $this->assertSame("'none'", $policy['object-src']);
        $this->assertSame('/api/csp-report', $policy['report-uri']);
    }

    public function test_every_script_of_a_page_carries_the_nonce_of_its_header(): void
    {
        $user = User::factory()->for(Team::factory())->create();

        $this->assertScriptsCarryNonce($this->get('/login'));
        $this->assertScriptsCarryNonce($this->actingAs($user)->get('/dashboard'));
    }

    /**
     * Inertia shows them in an iframe under the policy, and the nonce, of the page left open.
     */
    public function test_error_pages_carry_the_policy_and_no_inline_script(): void
    {
        $response = $this->get('/no-such-page')->assertNotFound()->assertHeader(self::OBSERVED);

        $this->assertSame(1, preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $tags));
        $this->assertSame(['<script src="/error-theme.js">'], $tags[0]);
        $this->assertFileExists(public_path('error-theme.js'));
    }

    public function test_the_maintenance_page_carries_the_policy(): void
    {
        $this->artisan('down');

        try {
            $this->get('/login')->assertServiceUnavailable()->assertHeader(self::OBSERVED);
        } finally {
            $this->artisan('up');
        }
    }

    public function test_the_nonce_changes_on_each_request(): void
    {
        $this->assertNotSame($this->nonce($this->get('/login')), $this->nonce($this->get('/login')));
    }

    /**
     * @param  array{host: ?string, port: ?string, scheme: string}  $realtime
     */
    #[DataProvider('realtimeAddresses')]
    public function test_the_realtime_host_comes_from_the_configuration(array $realtime, string $expected): void
    {
        config(['csp.realtime' => $realtime]);

        $this->assertSame($expected, $this->directives($this->get('/login'))['connect-src']);
    }

    /**
     * @return array<string, array{array{host: ?string, port: ?string, scheme: string}, string}>
     */
    public static function realtimeAddresses(): array
    {
        return [
            'default port' => [['host' => 'ws.example.com', 'port' => '443', 'scheme' => 'https'], "'self' wss://ws.example.com"],
            'other port' => [['host' => 'localhost', 'port' => '8080', 'scheme' => 'http'], "'self' ws://localhost:8080"],
            'no port' => [['host' => 'ws.example.com', 'port' => null, 'scheme' => 'https'], "'self' wss://ws.example.com"],
            'no realtime' => [['host' => null, 'port' => null, 'scheme' => 'https'], "'self'"],
        ];
    }

    public function test_json_responses_carry_no_policy(): void
    {
        $user = User::factory()->for(Team::factory())->create();

        $responses = [
            $this->getJson('/api/health'),
            $this->getJson('/api/monitors')->assertUnauthorized(),
            $this->get('/asset-version'),
            $this->actingAs($user)->get('/monitors', ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->assetVersion()])->assertOk(),
        ];

        foreach ($responses as $response) {
            $response->assertHeaderMissing(self::OBSERVED)->assertHeaderMissing(self::ENFORCED);
        }
    }

    private function assetVersion(): string
    {
        return (string) $this->get('/asset-version')->json('version');
    }

    private function assertScriptsCarryNonce(TestResponse $response): void
    {
        preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $tags);

        $this->assertNotEmpty($tags[0]);

        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('nonce="'.$this->nonce($response).'"', $tag);
        }
    }

    private function nonce(TestResponse $response): string
    {
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $this->directives($response)['script-src'], $match));

        return $match[1];
    }

    /**
     * @return array<string, string>
     */
    private function directives(TestResponse $response): array
    {
        return collect(explode('; ', (string) $response->headers->get(self::OBSERVED)))
            ->mapWithKeys(function (string $directive): array {
                [$name, $sources] = explode(' ', $directive, 2);

                return [$name => $sources];
            })
            ->all();
    }
}
