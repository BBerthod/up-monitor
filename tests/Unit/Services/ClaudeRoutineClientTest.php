<?php

namespace Tests\Unit\Services;

use App\Services\Claude\ClaudeRoutineClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClaudeRoutineClientTest extends TestCase
{
    private const URL = 'https://api.anthropic.com/v1/claude_code/routines/trig_test123/fire';

    public function test_fire_posts_text_with_headers_and_returns_session_url(): void
    {
        Http::fake([
            self::URL => Http::response([
                'claude_code_session_id' => 's1',
                'claude_code_session_url' => 'https://claude.ai/code/s1',
            ], 200),
        ]);

        $result = (new ClaudeRoutineClient)->fire('trig_test123', 'sk-ant-oat01-test', 'hello');

        $this->assertTrue($result->ok);
        $this->assertSame(200, $result->status);
        $this->assertSame('https://claude.ai/code/s1', $result->sessionUrl);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $request->header('Authorization') === ['Bearer sk-ant-oat01-test']
                && $request->header('anthropic-version') === ['2026-10-21']
                && $request->data() === ['text' => 'hello'];
        });
    }

    public function test_429_returns_retry_after(): void
    {
        Http::fake([
            self::URL => Http::response(['error' => 'rate_limited'], 429, ['Retry-After' => '120']),
        ]);

        $result = (new ClaudeRoutineClient)->fire('trig_test123', 'sk-ant-oat01-test', 'hello');

        $this->assertFalse($result->ok);
        $this->assertSame(429, $result->status);
        $this->assertSame(120, $result->retryAfterSeconds);
        $this->assertFalse($result->isRetryable());
    }

    public function test_500_is_retryable(): void
    {
        Http::fake([self::URL => Http::response('boom', 500)]);

        $result = (new ClaudeRoutineClient)->fire('trig_test123', 'sk-ant-oat01-test', 'hello');

        $this->assertFalse($result->ok);
        $this->assertSame(500, $result->status);
        $this->assertTrue($result->isRetryable());
    }

    public function test_401_is_not_retryable_and_error_hides_token(): void
    {
        Http::fake([
            self::URL => Http::response('Invalid Bearer sk-ant-oat01-test rejected', 401),
        ]);

        $result = (new ClaudeRoutineClient)->fire('trig_test123', 'sk-ant-oat01-test', 'hello');

        $this->assertFalse($result->ok);
        $this->assertSame(401, $result->status);
        $this->assertFalse($result->isRetryable());
        $this->assertNotNull($result->error);
        $this->assertStringNotContainsString('sk-ant-oat01-test', $result->error);
    }

    public function test_connection_error_returns_status_zero(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 6: could not resolve host with Bearer sk-ant-oat01-test');
        });

        $result = (new ClaudeRoutineClient)->fire('trig_test123', 'sk-ant-oat01-test', 'hello');

        $this->assertFalse($result->ok);
        $this->assertSame(0, $result->status);
        $this->assertTrue($result->isRetryable());
        $this->assertStringNotContainsString('sk-ant-oat01-test', (string) $result->error);
    }
}
