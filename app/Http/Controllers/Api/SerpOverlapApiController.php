<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SerpOverlapRequest;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\Serp\SerpOverlap;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SerpOverlapApiController extends Controller
{
    public function __invoke(SerpOverlapRequest $request, SerpOverlap $overlap): JsonResponse
    {
        if (! $overlap->isConfigured()) {
            return response()->json(['message' => 'DataForSEO is not configured.'], 503);
        }

        try {
            $data = $overlap->compare((int) $request->user()->team_id, $request->string('query_a')->toString(),
                $request->string('query_b')->toString(), $request->string('market')->toString());
        } catch (DataForSeoBudgetExceeded) {
            return response()->json(['message' => 'Monthly DataForSEO research budget exceeded.'], 429);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'The same query is already being checked; retry shortly.'], 409);
        } catch (RuntimeException $e) {
            // SerpRequestRefused included. A lost reply is already in the ledger at its estimate.
            Log::channel('serp')->warning('SERP overlap check failed', ['team_id' => $request->user()->team_id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'DataForSEO SERP check failed.'], 502);
        }

        return response()->json(['data' => $data]);
    }
}
