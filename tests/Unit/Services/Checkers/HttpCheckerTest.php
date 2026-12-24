<?php

namespace Tests\Unit\Services\Checkers;

use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Models\Monitor;
use App\Models\Team;
use App\Services\Checkers\HttpChecker;
use App\Support\UrlSafetyValidator;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HttpCheckerTest extends TestCase
{
    use RefreshDatabase;

    private HttpChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checker = new HttpChecker;
    }

    // ──────────────────────────────────────────────────
    // Status code matching
    // ──────────────────────────────────────────────────

    public function test_http_200_with_expected_200_returns_up(): void
    {
        Http::fake(['https://example.com/*' => Http::response('OK', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertEquals(200, $result->statusCode);
        $this->assertNull($result->cause);
    }

    public function test_http_502_with_expected_200_returns_down(): void
    {
        Http::fake(['https://example.com/*' => Http::response('Bad Gateway', 502)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        // The real status code (502) must be stored — not a derived/default value.
        $this->assertEquals(502, $result->statusCode);
        $this->assertEquals(IncidentCause::STATUS_CODE, $result->cause);
    }

    public function test_http_404_with_expected_200_returns_down_with_actual_status_code(): void
    {
        Http::fake(['https://example.com/*' => Http::response('Not Found', 404)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(404, $result->statusCode);
        $this->assertEquals(IncidentCause::STATUS_CODE, $result->cause);
    }

    public function test_http_301_when_expected_301_returns_up(): void
    {
        Http::fake(['https://example.com/*' => Http::response('Moved', 301)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 301,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertEquals(301, $result->statusCode);
    }

    // ──────────────────────────────────────────────────
    // Keyword matching
    // ──────────────────────────────────────────────────

    public function test_keyword_present_in_body_returns_up(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('<html>Welcome to Example</html>', 200),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => 'Example',
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertNull($result->cause);
    }

    public function test_keyword_absent_from_body_returns_down(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('<html>Maintenance page</html>', 200),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => 'Example',
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(200, $result->statusCode);
        $this->assertEquals(IncidentCause::KEYWORD, $result->cause);
    }

    public function test_keyword_check_is_skipped_when_status_code_mismatch(): void
    {
        // Even if the keyword would be present, status code mismatch takes priority.
        Http::fake([
            'https://example.com/*' => Http::response('<html>Example body</html>', 503),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => 'Example',
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(503, $result->statusCode);
        $this->assertEquals(IncidentCause::STATUS_CODE, $result->cause);
    }

    public function test_null_keyword_skips_keyword_check(): void
    {
        Http::fake(['https://example.com/*' => Http::response('anything', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
    }

    // ──────────────────────────────────────────────────
    // Connection failures
    // ──────────────────────────────────────────────────

    public function test_connection_refused_returns_down_with_error_cause(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertNotEmpty($result->errorMessage);
        $this->assertEquals(IncidentCause::ERROR, $result->cause);
    }

    public function test_timeout_returns_down_with_timeout_cause(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Connection timeout after 15000 milliseconds');
        });

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertNotEmpty($result->errorMessage);
        $this->assertEquals(IncidentCause::TIMEOUT, $result->cause);
    }

    /**
     * @return array<string, array{0: string, 1: ?int, 2: IncidentCause}>
     */
    public static function connectionFailureCauses(): array
    {
        return [
            'curl errno 28, "timed out"' => ['cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received', 28, IncidentCause::TIMEOUT],
            'no errno, "timeout" in message' => ['Connection timeout', null, IncidentCause::TIMEOUT],
            'curl errno 6, DNS' => ['cURL error 6: Could not resolve host: example.com', 6, IncidentCause::ERROR],
        ];
    }

    #[DataProvider('connectionFailureCauses')]
    public function test_connection_failure_cause_follows_network_error_type(string $message, ?int $errno, IncidentCause $cause): void
    {
        Http::fake(function () use ($message, $errno) {
            $previous = $errno === null
                ? null
                : new GuzzleConnectException($message, new PsrRequest('GET', 'https://example.com/'), null, ['errno' => $errno]);

            throw new ConnectionException($message, 0, $previous);
        });

        $monitor = Monitor::factory()->for(Team::factory()->create())->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertSame($cause, $result->cause);
    }

    // ──────────────────────────────────────────────────
    // SSRF guard
    // ──────────────────────────────────────────────────

    public function test_private_ip_url_returns_down_with_ssrf_error(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'http://192.168.1.1/',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(0, $result->responseTimeMs);
        $this->assertEquals(IncidentCause::ERROR, $result->cause);
        $this->assertStringContainsString('private', strtolower($result->errorMessage));
        $this->assertSame([
            'type' => 'unsafe_url',
            'errno' => null,
            'message' => 'URL is not safe: http://192.168.1.1/ (IP 192.168.1.1 is in a blocked range (192.168.0.0/255.255.0.0))',
        ], $result->networkErrorDetail);
    }

    public function test_unresolved_host_keeps_a_dns_network_error_detail(): void
    {
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => []);
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/health?token=secret',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertSame(IncidentCause::ERROR, $result->cause);
        $this->assertSame([
            'type' => 'dns',
            'errno' => null,
            'message' => "URL is not safe: https://example.com/health (hostname 'example.com' did not resolve to any address)",
        ], $result->networkErrorDetail);
    }

    // ──────────────────────────────────────────────────
    // Response time is always measured
    // ──────────────────────────────────────────────────

    public function test_response_time_is_non_negative_on_success(): void
    {
        Http::fake(['https://example.com/*' => Http::response('OK', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertGreaterThanOrEqual(0, $result->responseTimeMs);
    }

    // ──────────────────────────────────────────────────
    // Redirect guard — follow_redirects=false
    // ──────────────────────────────────────────────────

    public function test_follow_redirects_false_sees_302_and_returns_up(): void
    {
        Http::fake(['https://example.com/*' => Http::response('', 302, ['Location' => 'https://www.amazon.fr/dp/B000001?tag=mytag-21'])]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/go/B000001',
            'expected_status_code' => 302,
            'follow_redirects' => false,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertEquals(302, $result->statusCode);
        $this->assertNull($result->cause);
    }

    public function test_follow_redirects_false_origin_returns_404_gives_down_status_code(): void
    {
        Http::fake(['https://example.com/*' => Http::response('Not Found', 404)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/go/B000001',
            'expected_status_code' => 302,
            'follow_redirects' => false,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(404, $result->statusCode);
        $this->assertEquals(IncidentCause::STATUS_CODE, $result->cause);
    }

    // ──────────────────────────────────────────────────
    // Redirect guard — redirect_location_keyword
    // ──────────────────────────────────────────────────

    public function test_redirect_location_keyword_present_returns_up(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('', 302, [
                'Location' => 'https://www.amazon.fr/dp/B000001?tag=mystore-21',
            ]),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/go/B000001',
            'expected_status_code' => 302,
            'follow_redirects' => false,
            'redirect_location_keyword' => 'amazon',
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertNull($result->cause);
    }

    public function test_redirect_location_keyword_absent_returns_down_keyword_cause(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('', 302, [
                'Location' => 'https://www.competitor.example.com/dp/B000001',
            ]),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/go/B000001',
            'expected_status_code' => 302,
            'follow_redirects' => false,
            'redirect_location_keyword' => 'amazon',
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertEquals(302, $result->statusCode);
        $this->assertEquals(IncidentCause::KEYWORD, $result->cause);
    }

    // ──────────────────────────────────────────────────
    // Custom request headers (affiliate /go/ referer guard)
    // ──────────────────────────────────────────────────

    public function test_custom_request_header_is_sent_with_the_check(): void
    {
        Http::fake(['https://example.com/*' => Http::response('OK', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/go/B000001',
            'expected_status_code' => 200,
            'keyword' => null,
            'request_headers' => ['Referer' => 'https://example.com/'],
        ]);

        $this->checker->check($monitor);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Referer', 'https://example.com/');
        });
    }

    public function test_custom_request_header_overrides_default_header_of_the_same_name(): void
    {
        Http::fake(['https://example.com/*' => Http::response('OK', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
            'request_headers' => ['User-Agent' => 'CustomBot/1.0'],
        ]);

        $this->checker->check($monitor);

        Http::assertSent(function ($request) {
            return $request->hasHeader('User-Agent', 'CustomBot/1.0');
        });
    }

    public function test_existing_monitor_without_new_fields_behaves_as_before(): void
    {
        // Regression guard: monitors created before this feature must keep working.
        Http::fake(['https://example.com/*' => Http::response('UP', 200)]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
            // follow_redirects defaults to true, redirect_location_keyword is null
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::UP, $result->status);
        $this->assertEquals(200, $result->statusCode);
        $this->assertNull($result->cause);
    }

    public function test_redirect_to_internal_address_is_not_followed(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('', 302, ['Location' => 'http://[::ffff:169.254.169.254]/latest/meta-data/']),
            '*' => Http::response('secret', 200),
        ]);

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => 'secret',
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertNull($result->statusCode);
    }

    // ──────────────────────────────────────────────────
    // 5xx response body excerpt
    // ──────────────────────────────────────────────────

    public function test_5xx_response_keeps_body_excerpt(): void
    {
        $body = '{"status":"error","checks":{"database":"ok","redis":"failed"}}';
        Http::fake(['https://example.com/*' => Http::response($body, 503, ['Content-Type' => 'application/json'])]);

        $monitor = Monitor::factory()->for(Team::factory())->create([
            'url' => 'https://example.com/api/health',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertEquals(CheckStatus::DOWN, $result->status);
        $this->assertSame($body, $result->responseBodyExcerpt);
    }

    public static function nonServerErrorCodes(): array
    {
        return ['200' => [200], '302' => [302], '404' => [404]];
    }

    #[DataProvider('nonServerErrorCodes')]
    public function test_2xx_3xx_and_4xx_responses_keep_no_body_excerpt(int $code): void
    {
        Http::fake(['https://example.com/*' => Http::response('{"status":"error"}', $code)]);

        $monitor = Monitor::factory()->for(Team::factory())->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
            'follow_redirects' => false,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertSame($code, $result->statusCode);
        $this->assertNull($result->responseBodyExcerpt);
    }

    public function test_body_excerpt_is_truncated_to_2kb_of_valid_utf8(): void
    {
        // 'é' is two bytes: an odd prefix pushes the 2048-byte cut into the
        // middle of a character, which must be dropped rather than split.
        $body = 'x'.str_repeat('é', 3000);

        $excerpt = HttpChecker::excerpt($body);

        $this->assertLessThanOrEqual(HttpChecker::EXCERPT_BYTES, strlen($excerpt));
        $this->assertSame(HttpChecker::EXCERPT_BYTES - 1, strlen($excerpt));
        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'));
        $this->assertStringStartsWith('xéé', $excerpt);
    }

    public function test_body_excerpt_drops_invalid_bytes_and_empty_bodies(): void
    {
        $excerpt = HttpChecker::excerpt("Fatal\0 error \xC3\x28 here");

        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'));
        $this->assertStringNotContainsString("\0", $excerpt);
        $this->assertStringStartsWith('Fatal error', $excerpt);
        $this->assertNull(HttpChecker::excerpt("  \n "));
    }

    // ──────────────────────────────────────────────────
    // Network error detail (no HTTP response)
    // ──────────────────────────────────────────────────

    public function test_curl_timeout_keeps_type_errno_message_and_timings(): void
    {
        // Same shape as Laravel wrapping a Guzzle curl rejection: the Guzzle
        // exception, with its handler context, is the previous exception.
        $message = 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received (see https://curl.se/libcurl/c/libcurl-errors.html) for https://example.com/health?token=abc123';
        Http::fake(function () use ($message) {
            throw new ConnectionException($message, 0, new GuzzleConnectException(
                $message,
                new PsrRequest('GET', 'https://example.com/health?token=abc123'),
                null,
                ['errno' => 28, 'error' => 'Operation timed out', 'namelookup_time' => 0.0123, 'connect_time' => 0.0456, 'appconnect_time' => 0.0, 'total_time' => 10.0011],
            ));
        });

        $monitor = Monitor::factory()->for(Team::factory())->create([
            'url' => 'https://example.com/health',
            'expected_status_code' => 200,
        ]);

        $detail = $this->checker->check($monitor)->networkErrorDetail;

        $this->assertSame('timeout', $detail['type']);
        $this->assertSame(28, $detail['errno']);
        $this->assertSame(['namelookup' => 12, 'connect' => 46, 'appconnect' => 0, 'total' => 10001], $detail['timings_ms']);
        $this->assertStringStartsWith('cURL error 28: Operation timed out', $detail['message']);
        $this->assertStringEndsWith('for https://example.com/health', $detail['message']);
        $this->assertStringNotContainsString('abc123', $detail['message']);
    }

    public function test_plain_connection_exception_keeps_detail_without_timings(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 6: Could not resolve host: example.com');
        });

        $monitor = Monitor::factory()->for(Team::factory())->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
        ]);

        $this->assertSame([
            'type' => 'dns',
            'errno' => 6,
            'message' => 'cURL error 6: Could not resolve host: example.com',
        ], $this->checker->check($monitor)->networkErrorDetail);
    }

    public static function networkErrors(): array
    {
        return [
            'curl 7' => [7, 'cURL error 7: Failed to connect to example.com port 443', 'connection_refused'],
            'curl 35' => [35, 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL', 'tls'],
            'curl 60' => [60, 'cURL error 60: SSL certificate problem: certificate has expired', 'tls'],
            'curl 52' => [52, 'cURL error 52: Empty reply from server', 'other'],
            'message: refused' => [null, 'Connection refused', 'connection_refused'],
            'message: timed out' => [null, 'Connection timed out', 'timeout'],
            'message: unknown' => [null, 'Something odd happened', 'other'],
        ];
    }

    #[DataProvider('networkErrors')]
    public function test_network_error_type_comes_from_errno_then_message(?int $errno, string $message, string $type): void
    {
        $previous = $errno === null ? null : new GuzzleRequestException($message, new PsrRequest('GET', 'https://example.com/'), null, null, ['errno' => $errno]);

        $detail = HttpChecker::networkErrorDetail(new ConnectionException($message, 0, $previous));

        $this->assertSame($type, $detail['type']);
    }

    public function test_long_network_error_message_is_truncated(): void
    {
        $detail = HttpChecker::networkErrorDetail(new ConnectionException('cURL error 7: '.str_repeat('é', 1000)));

        $this->assertSame(HttpChecker::NETWORK_ERROR_MESSAGE_CHARS, mb_strlen($detail['message']));
        $this->assertTrue(mb_check_encoding($detail['message'], 'UTF-8'));
        $this->assertSame('connection_refused', $detail['type']);
    }

    public static function httpResponseCodes(): array
    {
        return ['200' => [200], '503' => [503]];
    }

    #[DataProvider('httpResponseCodes')]
    public function test_http_response_keeps_no_network_error_detail(int $code): void
    {
        Http::fake(['https://example.com/*' => Http::response('body', $code)]);

        $monitor = Monitor::factory()->for(Team::factory())->create([
            'url' => 'https://example.com/',
            'expected_status_code' => 200,
            'keyword' => null,
        ]);

        $result = $this->checker->check($monitor);

        $this->assertSame($code, $result->statusCode);
        $this->assertNull($result->networkErrorDetail);
    }
}
