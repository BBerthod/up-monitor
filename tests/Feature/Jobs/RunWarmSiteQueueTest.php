<?php

namespace Tests\Feature\Jobs;

use App\Enums\WarmRunStatus;
use App\Jobs\RunWarmSite;
use App\Models\WarmRun;
use App\Models\WarmRunUrl;
use App\Models\WarmSite;
use App\Services\NotificationService;
use App\Services\WarmingService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Drives RunWarmSite through the real queue worker (database driver), so the retry
 * rules the worker applies (tries, retryUntil, retry_after) are exercised as in
 * production instead of calling handle() directly.
 */
class RunWarmSiteQueueTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Exceptions of the jobs the worker failed. failed_jobs is written by the
     * queue:work command, not by the worker, so JobFailed is what proves a failure.
     *
     * @var list<\Throwable>
     */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();

        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => match ($type) {
            DNS_A => [['ip' => '93.184.216.34']],
            default => [],
        });

        Http::fake([
            'https://example.com/*' => Http::response('OK', 200, ['cf-cache-status' => 'HIT']),
        ]);

        $this->freezeTime();

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $this->failures[] = $event->exception;
        });
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    private function queue(): DatabaseQueue
    {
        /** @var DatabaseQueue $queue */
        $queue = app('queue')->connection('database');

        return $queue;
    }

    private function work(): void
    {
        app('queue.worker')->runNextJob('database', 'warming', new WorkerOptions(
            backoff: 0,
            memory: 512,
            timeout: 0,
            sleep: 0,
            maxTries: 2,
        ));
    }

    /**
     * Reserve the job like a worker would (attempts + 1), then abandon it: the worker
     * was killed or the container restarted mid-run.
     */
    private function reserveAndAbandon(): void
    {
        $this->assertNotNull($this->queue()->pop('warming'));
    }

    private function site(): WarmSite
    {
        // 50 URLs: the old dispatch-time deadline was 50 x 15 s = 12.5 min.
        return WarmSite::factory()->create([
            'domain' => 'example.com',
            'urls' => ['https://example.com/a', 'https://example.com/b'],
            'max_urls' => 50,
            'last_warmed_at' => null,
        ]);
    }

    public function test_attempts_are_bounded_by_tries_not_by_a_dispatch_time_deadline(): void
    {
        $job = new RunWarmSite($this->site());

        $this->assertFalse(method_exists($job, 'retryUntil'));
        $this->assertSame(2, $job->tries);
        $this->assertSame(600, $job->timeout);
    }

    public function test_job_that_waited_in_the_queue_past_the_old_deadline_still_runs(): void
    {
        $site = $this->site();
        $this->queue()->push(new RunWarmSite($site), '', 'warming');

        // A single warming worker busy with other sites for 30 minutes.
        $this->travel(30)->minutes();
        $this->work();

        $this->assertCount(0, $this->failures);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(
            [WarmRunStatus::COMPLETED],
            WarmRun::where('warm_site_id', $site->id)->pluck('status')->all(),
        );
    }

    public function test_interrupted_attempt_is_retried_once_retry_after_has_passed(): void
    {
        $site = $this->site();
        $this->queue()->push(new RunWarmSite($site), '', 'warming');

        $this->reserveAndAbandon();

        // Past retry_after (and past the old 12.5 min deadline): the job is handed out again.
        $this->travel(13)->minutes();
        $this->work();

        $this->assertCount(0, $this->failures);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertTrue(
            WarmRun::where('warm_site_id', $site->id)->where('status', WarmRunStatus::COMPLETED)->exists(),
        );
    }

    public function test_interrupted_attempt_resumes_its_orphan_run_instead_of_leaving_it_running(): void
    {
        $site = $this->site();
        $this->queue()->push(new RunWarmSite($site), '', 'warming');

        // The first attempt opened its run, stored its URLs, then was killed during the
        // verification pass: the run stays "running" with rows already written.
        $this->reserveAndAbandon();
        $orphan = WarmRun::create([
            'warm_site_id' => $site->id,
            'status' => WarmRunStatus::RUNNING,
            'urls_total' => 0,
            'urls_hit' => 0,
            'urls_miss' => 0,
            'urls_error' => 0,
            'avg_response_ms' => 0,
            'started_at' => now(),
        ]);
        WarmRunUrl::insert([
            'warm_run_id' => $orphan->id,
            'url' => 'https://example.com/a',
            'status_code' => 200,
            'cache_status' => 'MISS',
            'response_time_ms' => 120,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travel(13)->minutes();
        $this->work();

        $this->assertCount(0, $this->failures);
        $runs = WarmRun::where('warm_site_id', $site->id)->get();
        $this->assertCount(1, $runs);
        $this->assertSame($orphan->id, $runs->first()->id);
        $this->assertSame(WarmRunStatus::COMPLETED, $runs->first()->status);
        $this->assertSame(2, $runs->first()->urls_total);
        $this->assertSame(now()->getTimestamp(), $runs->first()->started_at->getTimestamp());
        $this->assertSame(2, WarmRunUrl::where('warm_run_id', $orphan->id)->count());
    }

    public function test_real_failure_fails_once_after_the_last_attempt_and_notifies_its_own_run(): void
    {
        $site = $this->site();

        $this->mock(WarmingService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolveUrls')->twice()->andThrow(new RuntimeException('sitemap parser crashed'));
        });

        $notified = [];
        $this->mock(NotificationService::class, function (MockInterface $mock) use (&$notified): void {
            $mock->shouldReceive('notifyWarmingFailed')->once()
                ->andReturnUsing(function (WarmSite $warmSite, WarmRun $run) use (&$notified): void {
                    $notified[] = $run->id;
                });
        });

        $this->queue()->push(new RunWarmSite($site), '', 'warming');

        $this->work();                  // attempt 1 throws, released with the 300 s backoff
        $this->assertCount(0, $this->failures);

        $this->travel(301)->seconds();
        $this->work();                  // attempt 2 throws: tries exhausted

        $this->travel(2)->hours();
        $this->work();                  // nothing left to run

        $this->assertCount(1, $this->failures);
        $this->assertInstanceOf(RuntimeException::class, $this->failures[0]);
        $this->assertDatabaseCount('jobs', 0);

        // One run per attempt, no extra run created by failed().
        $runs = WarmRun::where('warm_site_id', $site->id)->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertSame([WarmRunStatus::FAILED, WarmRunStatus::FAILED], $runs->pluck('status')->all());
        $this->assertSame([$runs->last()->id], $notified);
    }

    public function test_repeated_interruptions_fail_once_without_a_warming_alert(): void
    {
        $site = $this->site();

        $this->mock(NotificationService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notifyWarmingFailed')->never();
        });

        $this->queue()->push(new RunWarmSite($site), '', 'warming');

        // Two attempts, each killed mid-run and leaving the run open.
        $this->reserveAndAbandon();
        $orphan = WarmRun::create([
            'warm_site_id' => $site->id,
            'status' => WarmRunStatus::RUNNING,
            'urls_total' => 0,
            'urls_hit' => 0,
            'urls_miss' => 0,
            'urls_error' => 0,
            'avg_response_ms' => 0,
            'started_at' => now(),
        ]);
        $this->travel(13)->minutes();
        $this->reserveAndAbandon();

        $this->travel(13)->minutes();
        $this->work();                  // third reservation: MaxAttemptsExceeded

        $this->assertCount(1, $this->failures);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $this->failures[0]);
        $this->assertDatabaseCount('jobs', 0);

        $runs = WarmRun::where('warm_site_id', $site->id)->get();
        $this->assertCount(1, $runs);
        $this->assertSame($orphan->id, $runs->first()->id);
        $this->assertSame(WarmRunStatus::FAILED, $runs->first()->status);
        $this->assertStringStartsWith('Interrupted:', $runs->first()->error_message);
        $this->assertNotNull($runs->first()->completed_at);
    }
}
