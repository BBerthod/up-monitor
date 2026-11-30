<?php

namespace Tests\Unit\Support;

use App\Support\SafeHttp;
use App\Support\UrlSafetyValidator;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SafeHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => match (true) {
            $type === DNS_A && $host === 'public.example' => [['ip' => '93.184.216.34']],
            $type === DNS_A && $host === 'internal.example' => [['ip' => '10.0.0.5']],
            default => [],
        });
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_connection_is_pinned_to_the_validated_ip(): void
    {
        $captured = [];
        $handler = SafeHttp::middleware()(function ($request, array $options) use (&$captured) {
            $captured = $options;

            return new Response(200);
        });

        $handler(new Request('GET', 'https://public.example/path'), []);

        $this->assertSame(['public.example:443:93.184.216.34'], $captured['curl'][CURLOPT_RESOLVE]);
    }

    public function test_non_default_port_is_used_in_the_pin(): void
    {
        $captured = [];
        $handler = SafeHttp::middleware()(function ($request, array $options) use (&$captured) {
            $captured = $options;

            return new Response(200);
        });

        $handler(new Request('GET', 'http://public.example:8080/'), []);

        $this->assertSame(['public.example:8080:93.184.216.34'], $captured['curl'][CURLOPT_RESOLVE]);
    }

    public function test_unsafe_target_is_refused_before_any_request(): void
    {
        $called = false;
        $handler = SafeHttp::middleware()(function () use (&$called) {
            $called = true;

            return new Response(200);
        });

        try {
            $handler(new Request('GET', 'http://internal.example/'), []);
            $this->fail('Expected a ConnectException.');
        } catch (ConnectException) {
            $this->assertFalse($called);
        }
    }

    public function test_mapped_ipv6_literal_is_refused(): void
    {
        Http::fake();

        $this->expectException(ConnectionException::class);

        SafeHttp::client()->get('http://[::ffff:169.254.169.254]/latest/meta-data/');
    }

    public function test_every_redirect_hop_is_validated(): void
    {
        Http::fake([
            'public.example/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '*' => Http::response('secret'),
        ]);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('URL is not safe: http://169.254.169.254');

        SafeHttp::client()->get('https://public.example/r');
    }

    public function test_a_refusal_is_told_apart_from_a_network_failure(): void
    {
        Http::fake();

        try {
            SafeHttp::client()->get('http://internal.example/');
            $this->fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            $this->assertTrue(SafeHttp::isRefusal($e));
        }

        $this->assertFalse(SafeHttp::isRefusal(new ConnectionException('Connection timed out')));
    }

    public function test_safe_request_goes_through(): void
    {
        Http::fake(['public.example/*' => Http::response('ok')]);

        $this->assertSame('ok', SafeHttp::client()->get('https://public.example/')->body());
    }
}
