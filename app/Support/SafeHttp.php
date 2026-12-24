<?php

namespace App\Support;

use App\Exceptions\UnsafeUrlException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * The single outbound HTTP client for user-controlled URLs (SSRF-safe).
 *
 * On every request it sends, redirect hops included, it:
 *  1. validates the target through UrlSafetyValidator::resolveSafe();
 *  2. pins the connection to the validated IP addresses (CURLOPT_RESOLVE), so
 *     the hostname cannot resolve to something else between the check and the
 *     connection (DNS rebinding).
 *
 * A blocked target surfaces as Illuminate\Http\Client\ConnectionException, like
 * any other network failure, so callers need no extra catch. A refusal is not
 * transient: callers that retry connection failures check isRefusal() first.
 *
 *   SafeHttp::client()->timeout(10)->post($url, $payload);
 */
class SafeHttp
{
    public static function client(): PendingRequest
    {
        return Http::withMiddleware(self::middleware());
    }

    /**
     * Whether the exception comes from SafeHttp refusing an unsafe target
     * (rather than a real network failure worth retrying).
     */
    public static function isRefusal(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof UnsafeUrlException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guzzle middleware: validate and pin each outgoing request.
     */
    public static function middleware(): callable
    {
        return static function (callable $handler): callable {
            return static function (RequestInterface $request, array $options) use ($handler) {
                $uri = $request->getUri();

                try {
                    $ips = UrlSafetyValidator::resolveSafe((string) $uri);
                } catch (UnsafeUrlException $e) {
                    throw new ConnectException($e->getMessage(), $request, $e);
                }

                $host = $uri->getHost();
                if (! in_array(trim($host, '[]'), $ips, true)) {
                    $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
                    $addresses = array_map(
                        static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
                        $ips,
                    );
                    $options['curl'][CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $addresses)];
                }

                return $handler($request, $options);
            };
        };
    }
}
