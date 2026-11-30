<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CheckDomainExpiry;
use App\Models\Site;
use App\Models\Team;
use App\Services\DomainExpiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckDomainExpiryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Job that records the pauses instead of sleeping.
     *
     * @return CheckDomainExpiry&object{pauses: list<int>}
     */
    private function recordingJob(): CheckDomainExpiry
    {
        return new class extends CheckDomainExpiry
        {
            /** @var list<int> */
            public array $pauses = [];

            protected function pause(int $milliseconds): void
            {
                $this->pauses[] = $milliseconds;
            }
        };
    }

    private function makeSites(int $count): void
    {
        $team = Team::factory()->create();

        for ($i = 1; $i <= $count; $i++) {
            Site::factory()->create([
                'team_id' => $team->id,
                'primary_domain' => "site{$i}.example.com",
                'is_active' => true,
            ]);
        }

        Http::fake([
            'data.iana.org/*' => Http::response(null, 500),
            'rdap.org/*' => Http::response(null, 429),
        ]);
    }

    public function test_tests_run_with_no_pause_by_default(): void
    {
        $this->assertSame(0, config('monitoring.domain_expiry.delay_ms'));
    }

    public function test_pauses_between_sites_but_not_before_the_first(): void
    {
        config(['monitoring.domain_expiry.delay_ms' => 250]);
        $this->makeSites(3);

        $job = $this->recordingJob();
        $job->handle(new DomainExpiryService);

        $this->assertSame([250, 250], $job->pauses);
    }

    public function test_does_not_pause_when_delay_is_zero(): void
    {
        config(['monitoring.domain_expiry.delay_ms' => 0]);
        $this->makeSites(3);

        $job = $this->recordingJob();
        $job->handle(new DomainExpiryService);

        $this->assertSame([], $job->pauses);
    }
}
