<?php

namespace App\Http\Controllers\Api;

use App\Enums\HeartbeatPingStatus;
use App\Http\Controllers\Controller;
use App\Models\Heartbeat;
use App\Services\HeartbeatPingRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Receives pings from scheduled tasks running outside Up.
 *
 * WHY THE TOKEN MAY TRAVEL IN THE PATH
 * ────────────────────────────────────
 * The Bearer header is the better form and is supported first. But the callers
 * here are crontab lines and wp-cron hooks, where the realistic integration is
 * a single trailing command:
 *
 *   0 3 * * * /usr/local/bin/rebuild.sh && curl -fsS https://up.example/api/heartbeat/TOKEN
 *
 * Refusing that shape would mean the feature goes unused on exactly the tasks
 * it exists for. The same trade-off is already accepted for event ingestion.
 * The token is single-purpose — it can record a ping and nothing else — so the
 * exposure is bounded to a forged all-clear, which the operator would notice
 * as a task that reports success while producing no work.
 */
class HeartbeatController extends Controller
{
    /**
     * Record a ping and clear any open alert for this heartbeat.
     *
     * A bare ping (no parameter) is a success, exactly as before. Optional
     * parameters, in the query string or a JSON body: status (success|fail|start),
     * duration_seconds, size_bytes, exit_code, message.
     */
    public function ping(Request $request, HeartbeatPingRecorder $recorder, ?string $token = null): JsonResponse
    {
        // Header first, path as the documented fallback. Auth is resolved before
        // anything else so an unknown token always yields 401 rather than
        // leaking whether the endpoint expects a body.
        $plainToken = $request->bearerToken() ?? $token;

        if ($plainToken === null || $plainToken === '') {
            return response()->json(['error' => 'Missing token'], 401);
        }

        $heartbeat = Heartbeat::findByToken($plainToken);

        if ($heartbeat === null) {
            return response()->json(['error' => 'Invalid or inactive heartbeat token'], 401);
        }

        // Validated here, after authentication: an unknown token must answer 401
        // whatever the query string holds. Done by hand because a ValidationException
        // redirects a caller that does not send Accept: application/json, and the
        // callers here are curl one-liners.
        $validator = Validator::make($request->all(), [
            'status' => ['nullable', 'string', Rule::in(array_column(HeartbeatPingStatus::cases(), 'value'))],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:604800'],
            'size_bytes' => ['nullable', 'integer', 'min:0', 'max:9007199254740992'],
            'exit_code' => ['nullable', 'integer', 'min:0', 'max:255'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid ping parameters',
                'errors' => $validator->errors(),
            ], 422);
        }

        $input = $validator->validated();

        $recovered = $recorder->record(
            $heartbeat,
            HeartbeatPingStatus::from($input['status'] ?? HeartbeatPingStatus::SUCCESS->value),
            [
                'duration_seconds' => isset($input['duration_seconds']) ? (int) $input['duration_seconds'] : null,
                'size_bytes' => isset($input['size_bytes']) ? (int) $input['size_bytes'] : null,
                'exit_code' => isset($input['exit_code']) ? (int) $input['exit_code'] : null,
                'message' => isset($input['message']) ? (trim((string) $input['message']) ?: null) : null,
            ],
        );

        return response()->json([
            'status' => 'ok',
            'name' => $heartbeat->name,
            'recovered' => $recovered,
            'next_due_at' => $heartbeat->fresh()->dueAt()?->toIso8601String(),
        ]);
    }
}
