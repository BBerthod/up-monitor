<?php

namespace Tests\Feature\Services;

use App\Services\KpiCollector;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Response;
use ReflectionMethod;
use Tests\TestCase;

/**
 * TTFB is timed to the first response byte, not to the end of the download:
 * a heavy page body must not read as a slow server.
 */
class KpiCollectorTtfbTest extends TestCase
{
    private function timeToFirstByteMs(Response $response, float $elapsedMs): float
    {
        $method = new ReflectionMethod(KpiCollector::class, 'timeToFirstByteMs');

        return $method->invoke(app(KpiCollector::class), $response, $elapsedMs);
    }

    private function response(array $handlerStats): Response
    {
        $response = new Response(new PsrResponse(200));
        $response->transferStats = new TransferStats(
            new Request('GET', 'https://example.com'),
            null,
            0.9,
            null,
            $handlerStats,
        );

        return $response;
    }

    public function test_uses_the_time_to_the_first_byte_reported_by_curl(): void
    {
        $response = $this->response(['starttransfer_time' => 0.042, 'total_time' => 0.9]);

        $this->assertEqualsWithDelta(42.0, $this->timeToFirstByteMs($response, 900.0), 0.001);
    }

    public function test_falls_back_to_the_elapsed_time_when_the_handler_reports_no_stats(): void
    {
        $this->assertSame(900.0, $this->timeToFirstByteMs($this->response([]), 900.0));
        $this->assertSame(900.0, $this->timeToFirstByteMs(new Response(new PsrResponse(200)), 900.0));
    }
}
