<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CheckCloudflareRangesCommandTest extends TestCase
{
    private const V4 = 'https://www.cloudflare.com/ips-v4';

    private const V6 = 'https://www.cloudflare.com/ips-v6';

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function configured(): array
    {
        $ranges = config('trustedproxy.cloudflare.ranges');

        return [
            array_values(array_filter($ranges, fn (string $r) => ! str_contains($r, ':'))),
            array_values(array_filter($ranges, fn (string $r) => str_contains($r, ':'))),
        ];
    }

    /**
     * @param  list<string>  $v4
     * @param  list<string>  $v6
     */
    private function fakeLists(array $v4, array $v6): void
    {
        Http::fake([
            self::V4 => Http::response(implode("\n", $v4)."\n"),
            self::V6 => Http::response(implode("\n", $v6)."\n"),
        ]);
    }

    public function test_identical_lists_exit_zero(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        [$v4, $v6] = $this->configured();
        // Order must not matter.
        $this->fakeLists(array_reverse($v4), array_reverse($v6));
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')->assertExitCode(0);

        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_range_added_by_cloudflare_is_reported(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        [$v4, $v6] = $this->configured();
        $this->fakeLists([...$v4, '203.0.113.0/24'], $v6);
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')
            ->expectsOutputToContain('203.0.113.0/24')
            ->assertExitCode(1);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_range_removed_by_cloudflare_is_reported(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        [$v4, $v6] = $this->configured();
        $removed = array_pop($v4);
        $this->fakeLists($v4, $v6);
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')
            ->expectsOutputToContain($removed)
            ->assertExitCode(1);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_network_failure_exits_one_without_concluding(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        Http::fake([
            self::V4 => Http::response('', 500),
            self::V6 => Http::response('', 500),
        ]);
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')->assertExitCode(1);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_invalid_response_exits_one(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        [, $v6] = $this->configured();
        $this->fakeLists(['<html>blocked</html>'], $v6);
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')->assertExitCode(1);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_empty_response_exits_one(): void
    {
        config(['trustedproxy.cloudflare.enabled' => true]);
        [, $v6] = $this->configured();
        $this->fakeLists([], $v6);
        Log::spy();

        $this->artisan('proxies:check-cloudflare-ranges')->assertExitCode(1);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_it_does_nothing_when_cloudflare_is_disabled(): void
    {
        config(['trustedproxy.cloudflare.enabled' => false]);
        Http::fake();

        $this->artisan('proxies:check-cloudflare-ranges')->assertExitCode(0);

        Http::assertNothingSent();
    }
}
