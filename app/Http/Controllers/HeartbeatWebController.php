<?php

namespace App\Http\Controllers;

use App\Enums\HeartbeatKind;
use App\Http\Requests\StoreHeartbeatRequest;
use App\Http\Requests\UpdateHeartbeatRequest;
use App\Models\Heartbeat;
use App\Models\Site;
use App\Services\HeartbeatOverviewService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages heartbeats from the UI. Pings themselves are received by
 * Api\HeartbeatController.
 *
 * The plain token is flashed once ("newHeartbeat") on creation and on rotation;
 * only its hash is stored, so it cannot be shown again.
 */
class HeartbeatWebController extends Controller
{
    public function index(HeartbeatOverviewService $overview): Response
    {
        $this->authorize('viewAny', Heartbeat::class);

        return Inertia::render('Heartbeats/Index', [
            'heartbeats' => $overview->forCurrentTeam(),
            'sites' => Site::query()
                ->orderBy('primary_domain')
                ->get(['id', 'primary_domain'])
                ->map(fn (Site $site): array => ['id' => $site->id, 'name' => $site->primary_domain]),
        ]);
    }

    public function store(StoreHeartbeatRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $heartbeat = new Heartbeat([
            'team_id' => $request->user()->team_id,
            'site_id' => $validated['site_id'] ?? null,
            'name' => $validated['name'],
            'kind' => HeartbeatKind::from($validated['kind']),
            'expected_period_minutes' => $validated['expected_period_minutes'],
            'grace_minutes' => $validated['grace_minutes'],
            'is_active' => $validated['is_active'] ?? true,
        ]);
        $plain = $heartbeat->regenerateToken();
        $heartbeat->save();

        return to_route('heartbeats.index')
            ->with('success', "Heartbeat \"{$heartbeat->name}\" created.")
            ->with('newHeartbeat', $this->reveal($heartbeat, $plain));
    }

    public function update(UpdateHeartbeatRequest $request, Heartbeat $heartbeat): RedirectResponse
    {
        $validated = $request->validated();

        $heartbeat->update([
            'site_id' => $validated['site_id'] ?? null,
            'name' => $validated['name'],
            'kind' => HeartbeatKind::from($validated['kind']),
            'expected_period_minutes' => $validated['expected_period_minutes'],
            'grace_minutes' => $validated['grace_minutes'],
            'is_active' => $validated['is_active'] ?? $heartbeat->is_active,
        ]);

        return to_route('heartbeats.index')->with('success', "Heartbeat \"{$heartbeat->name}\" updated.");
    }

    public function destroy(Heartbeat $heartbeat): RedirectResponse
    {
        $this->authorize('delete', $heartbeat);

        $name = $heartbeat->name;
        $heartbeat->delete();

        return to_route('heartbeats.index')->with('success', "Heartbeat \"{$name}\" deleted.");
    }

    public function rotateToken(Heartbeat $heartbeat): RedirectResponse
    {
        $this->authorize('update', $heartbeat);

        $plain = $heartbeat->regenerateToken();
        $heartbeat->save();

        return to_route('heartbeats.index')
            ->with('success', "Token for \"{$heartbeat->name}\" rotated.")
            ->with('newHeartbeat', $this->reveal($heartbeat, $plain));
    }

    /**
     * @return array{id: int, name: string, kind: string, token: string, url: string}
     */
    private function reveal(Heartbeat $heartbeat, string $plain): array
    {
        return [
            'id' => $heartbeat->id,
            'name' => $heartbeat->name,
            'kind' => $heartbeat->kind->value,
            'token' => $plain,
            'url' => route('api.heartbeat.ping.token', ['token' => $plain]),
        ];
    }
}
