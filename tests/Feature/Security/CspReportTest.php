<?php

namespace Tests\Feature\Security;

use App\Services\CspReportJournal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * No RefreshDatabase on purpose: receiving a report must not need a database.
 */
class CspReportTest extends TestCase
{
    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = storage_path('framework/testing/csp-'.uniqid().'.log');
        config(['logging.channels.csp.driver' => 'single', 'logging.channels.csp.path' => $this->logPath]);
        Log::forgetChannel('csp');
    }

    protected function tearDown(): void
    {
        File::delete($this->logPath);

        parent::tearDown();
    }

    public function test_reports_are_grouped_by_directive_and_blocked_origin(): void
    {
        $this->report(['blocked-uri' => 'https://cdn.example.com/a.js?user=1'])->assertNoContent();
        $this->report(['blocked-uri' => 'https://cdn.example.com/b.js', 'document-uri' => 'https://up.example.com/monitors/12'])->assertNoContent();
        $this->report(['effective-directive' => 'connect-src', 'blocked-uri' => 'https://cdn.example.com/c'])->assertNoContent();

        $groups = $this->recorded();

        $this->assertCount(2, $groups);
        $this->assertSame(['script-src-elem', 'https://cdn.example.com', 2], [$groups[0]['directive'], $groups[0]['blocked'], $groups[0]['count']]);
        $this->assertSame(['/dashboard', '/monitors/{monitor}'], $groups[0]['pages']);
    }

    public function test_the_log_gets_one_line_per_group_and_per_day(): void
    {
        $this->report();
        $this->report();
        $this->assertSame(1, substr_count($this->logged(), 'CSP violation'));

        $this->travel(1)->days();
        $this->report();
        $this->assertSame(2, substr_count($this->logged(), 'CSP violation'));
    }

    public function test_tokens_and_query_strings_are_never_kept(): void
    {
        $this->report([
            'document-uri' => 'https://up.example.com/reset-password/s3cr3t-token?email=jane%40example.com',
            'referrer' => 'https://up.example.com/reset-password/s3cr3t-token',
            'source-file' => 'https://up.example.com/reset-password/s3cr3t-token',
            'blocked-uri' => 'https://jane:s3cr3t-token@cdn.example.com:8443/s3cr3t-token/a.js?key=s3cr3t-token#s3cr3t-token',
            'script-sample' => 's3cr3t-token',
        ]);
        $this->report(['document-uri' => 'https://up.example.com/unknown/s3cr3t-token', 'blocked-uri' => 'inline']);
        $this->report(['document-uri' => 'https://up.example.com/badge/s3cr3t-token.svg', 'blocked-uri' => 'data:text/html,s3cr3t-token']);

        $groups = $this->recorded();

        $this->assertSame(['https://cdn.example.com:8443', 'inline', 'data'], array_column($groups, 'blocked'));
        $this->assertSame([['/reset-password/{token}'], ['unknown'], ['/badge/{secret}.svg']], array_column($groups, 'pages'));

        foreach ([json_encode($groups), $this->logged()] as $written) {
            $this->assertStringNotContainsString('s3cr3t', $written);
            $this->assertStringNotContainsString('jane', $written);
        }
    }

    public function test_a_report_reads_and_writes_nothing_in_the_database(): void
    {
        DB::enableQueryLog();

        $this->report()->assertNoContent();

        $this->assertSame([], DB::getQueryLog());
        $this->assertCount(1, $this->recorded());
    }

    public function test_a_large_report_is_refused(): void
    {
        $this->report(['blocked-uri' => 'https://cdn.example.com/'.str_repeat('a', 17 * 1024)])->assertStatus(413);

        $this->assertSame([], $this->recorded());
    }

    public function test_anything_but_a_report_is_ignored(): void
    {
        foreach (['', 'not json', '"text"', '[]', '{"csp-report":"text"}', '{"csp-report":{}}', '{"csp-report":{"effective-directive":["img-src"]}}'] as $body) {
            $this->send($body)->assertNoContent();
        }

        $this->report(['effective-directive' => "forged\nline"])->assertNoContent();

        $this->assertSame([], $this->recorded());
        $this->assertSame('', $this->logged());
    }

    public function test_an_old_browser_report_is_read_from_the_violated_directive(): void
    {
        $this->report(['effective-directive' => null, 'violated-directive' => "img-src 'self' data:", 'blocked-uri' => 'https://img.example.com']);

        $this->assertSame('img-src', $this->recorded()[0]['directive']);
    }

    public function test_reports_are_throttled_per_address_without_touching_the_api_quota(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->report()->assertNoContent();
        }

        $this->report()->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->report()->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/health')->assertHeader('X-RateLimit-Remaining', 29);
    }

    public function test_the_journal_stops_growing_when_reports_are_forged(): void
    {
        $journal = app(CspReportJournal::class);

        for ($i = 0; $i < 205; $i++) {
            $journal->record(['effective-directive' => 'img-src', 'blocked-uri' => "https://{$i}.example.com"]);
        }

        $this->assertCount(200, $journal->summary()['groups']);
        $this->assertSame(5, $journal->summary()['ignored']);
        $this->artisan('csp:summary')->expectsOutputToContain('5 reports not recorded')->assertSuccessful();
    }

    public function test_browser_extensions_are_left_out_of_the_summary(): void
    {
        $this->report(['blocked-uri' => 'https://cdn.example.com/a.js']);
        $this->report(['blocked-uri' => 'chrome-extension']);
        $this->report(['blocked-uri' => 'moz-extension://3f1c/inject.js']);
        $this->report(['blocked-uri' => 'inline', 'source-file' => 'safari-web-extension://3f1c/inject.js']);
        $this->report(['blocked-uri' => 'https://gc.kis.v2.scr.kaspersky-labs.com/main.js']);

        $this->assertSame(['https://cdn.example.com'], array_column($this->recorded(), 'blocked'));

        $this->artisan('csp:summary')
            ->expectsOutputToContain('observation, nothing is blocked')
            ->expectsOutputToContain('https://cdn.example.com')
            ->doesntExpectOutputToContain('moz-extension')
            ->expectsOutputToContain('4 reports from browser extensions left out')
            ->assertSuccessful();

        $this->artisan('csp:summary --extensions')->expectsOutputToContain('moz-extension')->assertSuccessful();
    }

    public function test_the_summary_can_start_a_new_observation(): void
    {
        $this->report();

        $this->artisan('csp:summary --clear')->expectsOutputToContain('cdn.example.com')->assertSuccessful();
        $this->artisan('csp:summary')->expectsOutputToContain('No violation reported.')->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function report(array $fields = []): TestResponse
    {
        return $this->send((string) json_encode(['csp-report' => [
            'document-uri' => 'https://up.example.com/dashboard',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://cdn.example.com/a.js',
            ...$fields,
        ]]));
    }

    private function send(string $body): TestResponse
    {
        return $this->call('POST', '/api/csp-report', server: ['CONTENT_TYPE' => 'application/csp-report'], content: $body);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recorded(): array
    {
        return app(CspReportJournal::class)->summary()['groups'];
    }

    private function logged(): string
    {
        return File::exists($this->logPath) ? File::get($this->logPath) : '';
    }
}
