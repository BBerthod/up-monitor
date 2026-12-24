<?php

namespace App\Services\Checkers;

use App\Contracts\MonitorChecker;
use App\DTOs\CheckResult;
use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Exceptions\UnsafeUrlException;
use App\Models\Monitor;
use App\Support\SafeHttp;
use App\Support\UrlSafetyValidator;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\ConnectionException;

class HttpChecker implements MonitorChecker
{
    /** Size cap of the response body excerpt kept on a 5xx incident. */
    public const EXCERPT_BYTES = 2048;

    /** Size cap of the error message kept when no HTTP response came back. */
    public const NETWORK_ERROR_MESSAGE_CHARS = 500;

    public function check(Monitor $monitor): CheckResult
    {
        $startTime = microtime(true);
        $statusCode = null;
        $responseBodyExcerpt = null;
        $networkErrorDetail = null;
        $errorMessage = null;
        $status = CheckStatus::UP;
        $cause = null;

        try {
            UrlSafetyValidator::assertSafe($monitor->url);
        } catch (UnsafeUrlException $e) {
            return new CheckResult(
                status: CheckStatus::DOWN,
                responseTimeMs: 0,
                statusCode: null,
                sslExpiresAt: null,
                errorMessage: 'URL targets a private or reserved IP address',
                cause: IncidentCause::ERROR,
                // No request was sent, so no curl errno: keep the real reason, which
                // is often a host that did not resolve rather than a private address.
                networkErrorDetail: [
                    'type' => $e->unresolved ? 'dns' : 'unsafe_url',
                    'errno' => null,
                    'message' => self::networkErrorMessage($e->getMessage()),
                ],
            );
        }

        try {
            $response = $this->makeHttpRequest($monitor);
            $statusCode = $response->status();

            // A 5xx body often names what broke (e.g. a /health JSON listing
            // the failing check); keep a short excerpt for the incident.
            if ($statusCode >= 500) {
                $responseBodyExcerpt = self::excerpt($response->body());
            }

            if ($statusCode !== $monitor->expected_status_code) {
                $status = CheckStatus::DOWN;
                $cause = IncidentCause::STATUS_CODE;
            }

            if ($status === CheckStatus::UP && filled($monitor->keyword)) {
                if (! str_contains($response->body(), $monitor->keyword)) {
                    $status = CheckStatus::DOWN;
                    $cause = IncidentCause::KEYWORD;
                }
            }

            if ($status === CheckStatus::UP && filled($monitor->redirect_location_keyword)) {
                if ($statusCode >= 300 && $statusCode < 400) {
                    $location = $response->header('Location');
                    if (! str_contains((string) $location, $monitor->redirect_location_keyword)) {
                        $status = CheckStatus::DOWN;
                        $cause = IncidentCause::KEYWORD;
                    }
                }
            }
        } catch (ConnectionException $e) {
            $status = CheckStatus::DOWN;
            $errorMessage = $e->getMessage();
            $networkErrorDetail = self::networkErrorDetail($e);

            // curl reports timeouts as errno 28 ("Operation timed out"), not always
            // with the word "timeout": the network error type covers both.
            $cause = $networkErrorDetail['type'] === 'timeout'
                ? IncidentCause::TIMEOUT
                : IncidentCause::ERROR;
        }

        $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
        $sslExpiresAt = $this->checkSslExpiry($monitor->url);

        return new CheckResult(
            status: $status,
            responseTimeMs: $responseTimeMs,
            statusCode: $statusCode,
            sslExpiresAt: $sslExpiresAt,
            errorMessage: $errorMessage,
            cause: $cause,
            responseBodyExcerpt: $responseBodyExcerpt,
            networkErrorDetail: $networkErrorDetail,
        );
    }

    /**
     * What failed when no HTTP response came back: a readable type, the curl
     * errno, the message (query strings removed, capped) and, when curl reports
     * them, the phase timings in ms. Nothing from the request (headers, body)
     * is kept.
     *
     * @return array{type: string, errno: ?int, message: string, timings_ms?: array<string, int>}
     */
    public static function networkErrorDetail(ConnectionException $e): array
    {
        $message = $e->getMessage();
        $previous = $e->getPrevious();
        // Guzzle's ConnectException (timeout, DNS, refused) is not a RequestException;
        // both carry curl's errno and timings in their handler context.
        $context = $previous instanceof GuzzleConnectException || $previous instanceof GuzzleRequestException
            ? $previous->getHandlerContext()
            : [];

        $errno = isset($context['errno']) ? (int) $context['errno'] : null;
        if ($errno === null && preg_match('/cURL error (\d+)/', $message, $m)) {
            $errno = (int) $m[1];
        }

        $message = self::networkErrorMessage($message);

        $detail = [
            'type' => self::networkErrorType($errno, $message),
            'errno' => $errno,
            'message' => $message,
        ];

        $timings = [];
        foreach (['namelookup', 'connect', 'appconnect', 'total'] as $phase) {
            if (isset($context["{$phase}_time"]) && is_numeric($context["{$phase}_time"])) {
                $timings[$phase] = (int) round((float) $context["{$phase}_time"] * 1000);
            }
        }
        if ($timings !== []) {
            $detail['timings_ms'] = $timings;
        }

        return $detail;
    }

    /**
     * An error message safe to store: query strings removed (they may carry
     * tokens, so only scheme, host and path stay), valid UTF-8, capped.
     */
    private static function networkErrorMessage(string $message): string
    {
        $message = (string) preg_replace('#(https?://[^\s?\#]+)[?\#]\S*#i', '$1', $message);

        return mb_substr(mb_scrub(str_replace("\0", '', $message), 'UTF-8'), 0, self::NETWORK_ERROR_MESSAGE_CHARS);
    }

    /**
     * timeout, dns, connection_refused, tls or other, from the curl errno
     * (https://curl.se/libcurl/c/libcurl-errors.html), or from the message
     * when no errno is known.
     */
    private static function networkErrorType(?int $errno, string $message): string
    {
        $type = match ($errno) {
            28 => 'timeout',                        // CURLE_OPERATION_TIMEDOUT
            5, 6 => 'dns',                          // CURLE_COULDNT_RESOLVE_PROXY / _HOST
            7 => 'connection_refused',              // CURLE_COULDNT_CONNECT
            35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 => 'tls',
            default => null,
        };

        if ($type !== null) {
            return $type;
        }

        $lower = strtolower($message);

        return match (true) {
            str_contains($lower, 'timed out') || str_contains($lower, 'timeout') => 'timeout',
            str_contains($lower, 'resolve host') || str_contains($lower, 'name or service not known') => 'dns',
            str_contains($lower, 'connection refused') => 'connection_refused',
            str_contains($lower, 'ssl') || str_contains($lower, 'tls') || str_contains($lower, 'certificate') => 'tls',
            default => 'other',
        };
    }

    /**
     * First EXCERPT_BYTES bytes of a response body, cut on a character boundary
     * and cleaned so it stores as valid UTF-8 text (PostgreSQL rejects NUL bytes).
     */
    public static function excerpt(string $body): ?string
    {
        // Only a bounded prefix is cleaned; the margin absorbs removed NULs and
        // a character split by substr, which mb_strcut then drops.
        $text = mb_scrub(str_replace("\0", '', substr($body, 0, 4 * self::EXCERPT_BYTES)), 'UTF-8');
        $text = trim(mb_strcut($text, 0, self::EXCERPT_BYTES, 'UTF-8'));

        return $text === '' ? null : $text;
    }

    private function makeHttpRequest(Monitor $monitor)
    {
        $method = strtolower($monitor->method->value);

        $timeoutSeconds = $monitor->request_timeout_s ?? 15;

        // Custom headers (e.g. Referer for affiliate redirect guards behind a
        // gateway that returns 204 to referer-less requests) override the
        // defaults below when the same header name is set on both sides.
        $headers = array_merge([
            'User-Agent' => 'Up-Monitor/1.0 (+https://github.com/BBerthod/up-monitor)',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ], $monitor->request_headers ?? []);

        $http = SafeHttp::client()->timeout($timeoutSeconds)
            ->connectTimeout(min($timeoutSeconds, 10))
            ->withHeaders($headers);

        // TLS verification is enabled by default. Users who manage their own
        // certificates (e.g. self-signed) can opt out via the verify_tls flag.
        if ($monitor->verify_tls === false) {
            $http = $http->withoutVerifying();
        }

        // Redirect following is enabled by default. Monitors that need to assert
        // on a 3xx response (e.g. affiliate redirect guards) must opt out so that
        // the raw redirect status code and Location header are visible.
        if ($monitor->follow_redirects === false) {
            $http = $http->withOptions(['allow_redirects' => false]);
        }

        return $http->{$method}($monitor->url);
    }

    private function checkSslExpiry(string $url): ?\DateTime
    {
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        try {
            $parsedUrl = parse_url($url);
            $host = $parsedUrl['host'] ?? null;

            if (! $host) {
                return null;
            }

            // Connect to the validated address, not to a second DNS lookup of
            // the hostname; peer_name keeps SNI on the real host.
            $ips = UrlSafetyValidator::resolveSafe($url);
            $address = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];

            $context = stream_context_create([
                'ssl' => [
                    'peer_name' => $host,
                    'capture_peer_cert' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);

            $socket = @stream_socket_client(
                "ssl://{$address}:443",
                $errno,
                $errstr,
                (int) config('monitoring.ssl_probe_timeout_seconds', 10),
                STREAM_CLIENT_CONNECT,
                $context
            );

            if (! $socket) {
                return null;
            }

            $params = stream_context_get_params($socket);
            $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate']);
            fclose($socket);

            if (! $cert || ! isset($cert['validTo_time_t'])) {
                return null;
            }

            return (new \DateTime)->setTimestamp($cert['validTo_time_t']);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
