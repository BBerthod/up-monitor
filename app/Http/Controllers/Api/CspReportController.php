<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CspReportJournal;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives the violation reports browsers send for the content security policy.
 *
 * Public by nature: any visitor's browser posts here, without session nor CSRF token. The body
 * is bounded, the route is throttled (`csp-report` limiter) and nothing reaches the database.
 */
class CspReportController extends Controller
{
    /** A report repeats the policy and three URLs: 2 KB is common, 16 KB leaves room for long URLs. */
    private const MAX_BYTES = 16 * 1024;

    public function __invoke(Request $request, CspReportJournal $journal): Response
    {
        $body = (string) stream_get_contents($request->getContent(asResource: true), self::MAX_BYTES + 1);

        abort_if(strlen($body) > self::MAX_BYTES, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);

        $report = json_decode($body, true)['csp-report'] ?? null;

        if (is_array($report)) {
            $journal->record($report);
        }

        return response()->noContent();
    }
}
