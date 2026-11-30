<?php

namespace App\Http\Controllers;

use App\Enums\ApiTokenScope;
use App\Http\Requests\UpdateTeamAlertSettingsRequest;
use App\Http\Requests\UpdateTeamRequest;
use App\Listeners\ResolveUptimeInsight;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\MonitorLighthouseScore;
use App\Services\TeamSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

class TeamSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $request->user()->team;

        // A signed-in user without a team has no settings to show.
        abort_if($team === null, 403);

        $members = $team->users()->get(['id', 'name', 'email', 'created_at']);
        $tokens = $request->user()->tokens()->latest()->get(['id', 'name', 'abilities', 'created_at', 'last_used_at'])
            ->map(fn (PersonalAccessToken $token) => [
                ...$token->only(['id', 'name', 'created_at', 'last_used_at']),
                'scope' => ApiTokenScope::fromAbilities($token->abilities)?->label() ?? implode(', ', $token->abilities),
            ]);
        $tokenScopes = array_map(
            fn (ApiTokenScope $scope) => ['value' => $scope->value, 'label' => $scope->label()],
            ApiTokenScope::cases(),
        );

        $weeklyReportEnabled = (bool) $request->user()->weekly_report_enabled;

        return Inertia::render('Settings/Index', compact('team', 'members', 'tokens', 'tokenScopes', 'weeklyReportEnabled'));
    }

    public function edit(Request $request, TeamSettings $settings): Response
    {
        $team = $request->user()->team;

        abort_if($team === null, 403);

        return Inertia::render('Settings/Alerts', [
            'overrides' => (object) $settings->overrides($team),
            'defaults' => $settings->defaults(),
        ]);
    }

    public function update(UpdateTeamAlertSettingsRequest $request, TeamSettings $settings): RedirectResponse
    {
        $settings->update($request->user()->team, $request->validated());

        return back()->with('success', 'Alert settings updated.');
    }

    public function updateTeam(UpdateTeamRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $attributes = array_key_exists('sla_target', $validated)
            ? ['sla_target' => $validated['sla_target']]
            : ['name' => $validated['name']];

        $request->user()->team->update($attributes);

        return back()->with('success', 'Team updated.');
    }

    public function createToken(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'scope' => ['sometimes', 'string', Rule::enum(ApiTokenScope::class)],
        ]);
        $scope = $request->enum('scope', ApiTokenScope::class) ?? ApiTokenScope::FULL;
        $token = $request->user()->createToken($validated['name'], $scope->abilities());

        return back()->with([
            'success' => 'API Token created successfully.',
            'newToken' => $token->plainTextToken,
        ]);
    }

    public function deleteToken(Request $request, int $tokenId): RedirectResponse
    {
        $request->user()->tokens()->where('id', $tokenId)->delete();

        return back()->with('success', 'Token revoked.');
    }

    public function updateWeeklyReport(Request $request): RedirectResponse
    {
        $validated = $request->validate(['enabled' => 'required|boolean']);
        $request->user()->update(['weekly_report_enabled' => $validated['enabled']]);

        return back()->with('success', 'Weekly report preference updated.');
    }

    public function purgeAll(Request $request): RedirectResponse
    {
        abort_if($request->user()->team === null, 403);

        $validated = $request->validate([
            'target' => ['required', 'string', 'in:checks,incidents,lighthouse'],
            'period' => ['required', 'string', 'in:all,30d,90d,1y'],
        ]);

        $before = match ($validated['period']) {
            '30d' => now()->subDays(30),
            '90d' => now()->subDays(90),
            '1y' => now()->subYear(),
            default => null,
        };

        $monitorIds = $request->user()->team->monitors()->pluck('id');

        match ($validated['target']) {
            'checks' => MonitorCheck::whereIn('monitor_id', $monitorIds)
                ->when($before, fn ($q) => $q->where('checked_at', '<', $before))
                ->delete(),
            'incidents' => $this->purgeIncidents($monitorIds, $before),
            'lighthouse' => MonitorLighthouseScore::whereIn('monitor_id', $monitorIds)
                ->when($before, fn ($q) => $q->where('scored_at', '<', $before))
                ->delete(),
        };

        foreach ($monitorIds as $id) {
            Cache::forget("monitor:{$id}:uptime");
            Cache::forget("monitor:{$id}:heatmap");
            Cache::forget("monitor:{$id}:incident_stats");
        }

        return back()->with('success', 'Data purged successfully.');
    }

    private function purgeIncidents($monitorIds, ?\Illuminate\Support\Carbon $before): void
    {
        $open = MonitorIncident::whereIn('monitor_id', $monitorIds)
            ->when($before, fn ($q) => $q->where('started_at', '<', $before))
            ->active()
            ->get();

        $affectedMonitorIds = $open->pluck('monitor_id')->unique();

        foreach ($open as $incident) {
            $incident->resolve();
        }

        foreach ($affectedMonitorIds as $monitorId) {
            ResolveUptimeInsight::acknowledgeIfMonitorHasNoOpenIncidents($monitorId);
        }

        MonitorIncident::whereIn('monitor_id', $monitorIds)
            ->when($before, fn ($q) => $q->where('started_at', '<', $before))
            ->delete();
    }
}
