<?php

namespace App\Http\Controllers;

use App\Models\DeployEvent;
use App\Models\SmokeTestConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DeploymentController extends Controller
{
    public function index(Request $request): Response
    {
        $teamId = $this->teamId($request);

        $deployEvents = DeployEvent::query()
            ->forTeam($teamId)
            ->when($request->input('application_id'), fn ($q, $v) => $q->where('application_id', $v))
            ->when($request->input('status'), fn ($q, $v) => $q->where('smoke_test_status', $v))
            ->orderByDesc('deployed_at')
            ->paginate(20)
            ->withQueryString();

        $smokeTestConfigs = SmokeTestConfig::query()->forTeam($teamId)->orderBy('application_name')->get();

        $applicationIds = DeployEvent::query()->forTeam($teamId)->distinct()->pluck('application_id');

        return Inertia::render('Deployments/Index', [
            'deployEvents' => $deployEvents,
            'smokeTestConfigs' => $smokeTestConfigs,
            'applicationIds' => $applicationIds,
            'filters' => $request->only(['application_id', 'status']),
        ]);
    }

    public function storeSmokeTestConfig(Request $request): RedirectResponse
    {
        $teamId = $this->teamId($request);

        $validated = $request->validate([
            'application_id' => ['required', 'string', 'max:255'],
            'application_name' => ['required', 'string', 'max:255'],
            'tests' => ['required', 'array', 'min:1'],
            'tests.*.url' => ['required', 'url'],
            'tests.*.expected_status' => ['required', 'integer', 'min:100', 'max:599'],
            'tests.*.expected_keyword' => ['nullable', 'string', 'max:500'],
            'tests.*.timeout_ms' => ['nullable', 'integer', 'min:100', 'max:30000'],
            'is_active' => ['boolean'],
        ]);

        SmokeTestConfig::updateOrCreate(
            ['team_id' => $teamId, 'application_id' => $validated['application_id']],
            $validated
        );

        return back()->with('success', 'Smoke test configuration saved.');
    }

    public function destroySmokeTestConfig(Request $request, SmokeTestConfig $config): RedirectResponse
    {
        abort_unless($config->team_id === $this->teamId($request), 404);

        $config->delete();

        return back()->with('success', 'Smoke test configuration deleted.');
    }

    /** Deployments belong to a team: a user without one has nothing to see or change. */
    private function teamId(Request $request): int
    {
        $teamId = $request->user()->team_id;

        abort_if($teamId === null, 403);

        return (int) $teamId;
    }
}
