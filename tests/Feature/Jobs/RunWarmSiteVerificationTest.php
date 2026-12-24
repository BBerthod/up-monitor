<?php

namespace Tests\Feature\Jobs;

use App\Enums\WarmRunStatus;
use App\Jobs\RunWarmSite;
use App\Models\WarmRun;
use App\Models\WarmSite;
use App\Services\WarmingService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Cache-efficacy verification pass: after the warming loop, a sample of the warmed
 * URLs is re-requested; hit_ratio reflects that pass, first_access_hit_ratio keeps
 * the first access.
 */
class RunWarmSiteVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => match ($type) {
            DNS_A => [['ip' => '93.184.216.34']],
            default => [],
        });
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    /** First access EXPIRED, second access with the given cf-cache-status. */
    private function expiredThen(string $second): mixed
    {
        return Http::sequence()
            ->push('OK', 200, ['cf-cache-status' => 'EXPIRED'])
            ->push('OK', 200, ['cf-cache-status' => $second]);
    }

    private function site(array $urls): WarmSite
    {
        return WarmSite::factory()->create([
            'domain' => 'example.com',
            'urls' => $urls,
            'max_urls' => 50,
            'last_warmed_at' => null,
        ]);
    }

    public function test_verification_pass_measures_hits_on_second_access(): void
    {
        Http::fake([
            'https://example.com/a' => $this->expiredThen('HIT'),
            'https://example.com/b' => $this->expiredThen('HIT'),
        ]);

        (new RunWarmSite($this->site(['https://example.com/a', 'https://example.com/b'])))
            ->handle(app(WarmingService::class));

        $run = WarmRun::first();
        $this->assertEquals(WarmRunStatus::COMPLETED, $run->status);
        $this->assertSame(0, $run->urls_hit);
        $this->assertSame(2, $run->verify_total);
        $this->assertSame(2, $run->verify_hit);
        $this->assertSame(1.0, $run->hit_ratio);
        $this->assertSame(0.0, $run->first_access_hit_ratio);
    }

    public function test_mixed_verification_result(): void
    {
        Http::fake([
            'https://example.com/a' => $this->expiredThen('HIT'),
            'https://example.com/b' => $this->expiredThen('EXPIRED'),
        ]);

        (new RunWarmSite($this->site(['https://example.com/a', 'https://example.com/b'])))
            ->handle(app(WarmingService::class));

        $run = WarmRun::first();
        $this->assertSame(2, $run->verify_total);
        $this->assertSame(1, $run->verify_hit);
        $this->assertSame(0.5, $run->hit_ratio);
        $this->assertSame(0.0, $run->first_access_hit_ratio);
    }

    public function test_verification_is_skipped_when_the_time_budget_is_exhausted(): void
    {
        // Only the pause between two URLs spends the budget, not the speed of the machine.
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);

        Http::fake([
            'https://example.com/*' => Http::response('OK', 200, ['cf-cache-status' => 'HIT']),
        ]);

        $job = new RunWarmSite($this->site([
            'https://example.com/a',
            'https://example.com/b',
            'https://example.com/c',
        ]));
        // 31s timeout - 30s margin = 1s budget: spent by the loop, nothing left to verify.
        $job->timeout = 31;
        $job->handle(app(WarmingService::class));

        $run = WarmRun::first();
        $this->assertEquals(WarmRunStatus::COMPLETED, $run->status);
        $this->assertNull($run->verify_total);
        $this->assertNull($run->verify_hit);
        $this->assertFalse($run->hasVerification());
        // Falls back to the first access: both fetched URLs were hits.
        $this->assertSame(1.0, $run->hit_ratio);
    }

    public function test_run_without_verification_data_keeps_the_first_access_ratio(): void
    {
        $old = WarmRun::factory()->create([
            'urls_total' => 20, 'urls_hit' => 5, 'urls_miss' => 15, 'urls_error' => 0,
            'verify_total' => null, 'verify_hit' => null,
        ]);
        $zero = WarmRun::factory()->create([
            'urls_total' => 20, 'urls_hit' => 10, 'urls_miss' => 10, 'urls_error' => 0,
            'verify_total' => 0, 'verify_hit' => 0,
        ]);

        $this->assertFalse($old->hasVerification());
        $this->assertSame(0.25, $old->hit_ratio);
        $this->assertSame(0.25, $old->first_access_hit_ratio);
        $this->assertSame(0.5, $zero->hit_ratio);
    }

    public function test_verification_samples_at_most_ten_urls(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('OK', 200, ['cf-cache-status' => 'HIT']),
        ]);

        $urls = array_map(static fn (int $i): string => "https://example.com/p{$i}", range(1, 12));

        (new RunWarmSite($this->site($urls)))->handle(app(WarmingService::class));

        $run = WarmRun::first();
        $this->assertSame(12, $run->urls_total);
        $this->assertSame(10, $run->verify_total);
    }
}
