<?php

namespace App\Http\Controllers\Api;

use App\DTOs\ContainerIngestResult;
use App\Enums\InsightType;
use App\Events\ContainersSnapshotReceived;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreContainerSnapshotRequest;
use App\Models\Insight;
use App\Models\Server;
use App\Services\Containers\ContainerHealthDetector;
use App\Services\Containers\ContainerSnapshotIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ContainerSnapshotController extends Controller
{
    public function store(Request $request, ContainerSnapshotIngestor $ingestor): JsonResponse
    {
        $bearer = $request->bearerToken();
        if ($bearer === null) {
            return response()->json(['error' => 'Missing token'], 401);
        }

        $server = Server::withoutGlobalScopes()
            ->where('ingest_token_hash', Server::hashIngestToken($bearer))
            ->where('is_active', true)
            ->first();

        if ($server === null) {
            return response()->json(['error' => 'Invalid or inactive server token'], 401);
        }

        if (strlen($request->getContent()) > 2 * 1024 * 1024) {
            return response()->json(['error' => 'Snapshot exceeds 2 MiB'], 413);
        }

        $request = StoreContainerSnapshotRequest::createFrom($request);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        $snapshot = $request->validated();

        try {
            $result = DB::transaction(function () use ($server, $snapshot, $ingestor): ?ContainerIngestResult {
                Server::withoutGlobalScopes()->whereKey($server->id)->lockForUpdate()->firstOrFail();
                $last = Cache::get('containers:last:'.$server->id);
                if ($last !== null && Carbon::parse($last)->diffInSeconds(now()) < 30) {
                    return null;
                }

                $result = $ingestor->ingest($server, $snapshot);
                Cache::put('containers:last:'.$server->id, now()->toIso8601String(), now()->addDay());

                return $result;
            });
        } catch (Throwable $e) {
            Log::error('ContainerSnapshotController: failed to store snapshot', [
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Failed to store snapshot'], 500);
        }

        if ($result === null) {
            return response()->json(['deduplicated' => true], 200);
        }

        try {
            app(ContainerHealthDetector::class)->evaluate($server, $result->containers);
        } catch (Throwable $e) {
            Log::error('ContainerSnapshotController: threshold evaluation failed', [
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $counts = Insight::withoutGlobalScopes()
                ->where('team_id', $server->team_id)
                ->where('server_id', $server->id)
                ->where('type', InsightType::CONTAINER_HEALTH->value)
                ->whereNull('acknowledged_at')
                ->selectRaw('severity, COUNT(*) AS aggregate')
                ->groupBy('severity')
                ->toBase()->pluck('aggregate', 'severity');

            ContainersSnapshotReceived::dispatch($server, [
                'total' => $result->services,
                'critical' => (int) ($counts['critical'] ?? 0),
                'warning' => (int) ($counts['warning'] ?? 0),
            ], Carbon::parse($snapshot['captured_at'])->toIso8601String());
        } catch (Throwable $e) {
            Log::warning('ContainerSnapshotController: broadcast failed', [
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['services' => $result->services, 'events' => $result->events], 201);
    }
}
