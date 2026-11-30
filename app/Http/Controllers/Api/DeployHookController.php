<?php

namespace App\Http\Controllers\Api;

use App\Enums\SmokeTestStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ReemitDownAlertsAfterDeployWindow;
use App\Jobs\RunPostDeploySmokeTests;
use App\Models\DeployEvent;
use App\Models\Monitor;
use App\Models\Site;
use App\Services\DeployFailureAlerter;
use App\Services\DeployTeamResolver;
use App\Services\SiteMilestoneService;
use App\Services\TeamSettings;
use App\Support\SecretRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class DeployHookController extends Controller
{
    public function dokploy(Request $request): JsonResponse
    {
        // Validate shared secret from header
        $secret = $request->header('X-Dokploy-Secret');
        $expected = config('services.dokploy.webhook_secret');

        if (empty($expected) || ! hash_equals($expected, (string) $secret)) {
            Log::warning('DeployHookController: invalid or missing X-Dokploy-Secret', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        try {
            $validated = $request->validate([
                'applicationId' => ['nullable', 'string', 'max:255'],
                'applicationName' => ['nullable', 'string', 'max:255'],
                'applicationType' => ['nullable', 'string', 'max:50'],
                'buildLink' => ['nullable', 'string', 'max:2048'],
                'commitSha' => ['nullable', 'string', 'max:40'],
                'deployedAt' => ['nullable', 'date'],
                'timestamp' => ['nullable', 'date'],
                'errorMessage' => ['nullable', 'string'],
                'status' => ['nullable', 'string'],
            ]);
        } catch (ValidationException $e) {
            // Keys only, never values: makes a future change of Dokploy's payload visible.
            Log::warning('DeployHookController: invalid payload', [
                'keys' => array_keys($request->all()),
                'errors' => array_keys($e->errors()),
            ]);

            throw $e;
        }

        // Dokploy's custom notification carries no applicationId: it is read from
        // buildLink (".../services/application|compose/<id>?tab=deployments").
        $resourceType = $validated['applicationType'] ?? null;
        $applicationId = $validated['applicationId'] ?? null;
        if (! empty($validated['buildLink'])
            && preg_match('#/services/(application|compose)/([^/?\#]+)#', $validated['buildLink'], $m)) {
            $resourceType = $m[1];
            $applicationId ??= $m[2];
        }
        $applicationId ??= $validated['applicationName'] ?? null;

        if (empty($applicationId)) {
            Log::warning('DeployHookController: no application identifier in payload', [
                'keys' => array_keys($request->all()),
            ]);

            throw ValidationException::withMessages([
                'applicationId' => 'applicationId, buildLink or applicationName is required.',
            ]);
        }

        $buildFailed = ($validated['status'] ?? null) === 'error';

        $deployEvent = DeployEvent::create([
            'team_id' => app(DeployTeamResolver::class)->resolve($applicationId, $validated['applicationName'] ?? null),
            'application_id' => $applicationId,
            'application_name' => $validated['applicationName'] ?? $applicationId,
            'commit_sha' => $validated['commitSha'] ?? null,
            'deployed_at' => $validated['timestamp'] ?? $validated['deployedAt'] ?? now(),
            'smoke_test_status' => $buildFailed ? SmokeTestStatus::FAILED : SmokeTestStatus::PENDING,
            // No column for a build error: carried as a single failed result so the
            // Deployments page shows it.
            'smoke_test_results' => $buildFailed ? [[
                'url' => $validated['buildLink'] ?? '',
                'passed' => false,
                'status_code' => null,
                'response_time_ms' => null,
                'error' => Str::limit(SecretRedactor::redact($validated['errorMessage'] ?? 'Build failed'), 500),
            ]] : null,
        ]);

        // A failed build leaves the previous version running: no smoke tests, no silence window.
        if ($buildFailed) {
            Log::info('DeployHookController: build error recorded', [
                'deploy_event_id' => $deployEvent->id,
                'application_id' => $deployEvent->application_id,
            ]);

            app(DeployFailureAlerter::class)->alert($deployEvent);

            return response()->json(['id' => $deployEvent->id], 200);
        }

        // Warm-up delay: containers are often still restarting right after the webhook.
        RunPostDeploySmokeTests::dispatch($deployEvent)->delay(now()->addSeconds(30));

        $sites = Site::withoutGlobalScopes()
            ->where('dokploy_app_id', $applicationId)
            ->when($resourceType, fn ($q, $type) => $q->where(
                fn ($q) => $q->whereNull('dokploy_resource_type')->orWhere('dokploy_resource_type', $type)
            ))
            ->get(['id', 'team_id']);

        // The silence window is a per-team setting: a Dokploy app is normally owned
        // by one team, but each team's sites get that team's own window regardless.
        foreach ($sites->groupBy('team_id') as $teamId => $teamSites) {
            $until = now()->addMinutes((int) app(TeamSettings::class)->get((int) $teamId, 'deploy_silence_minutes'));
            $monitors = Monitor::withoutGlobalScopes()->whereIn('site_id', $teamSites->pluck('id'));
            $monitorIds = (clone $monitors)->pluck('id')->all();
            $monitors->update(['deploying_until' => $until]);

            // NotificationService drops "down" alerts while deploying_until is in the
            // future and never retries them: when the window ends, re-send the ones
            // for monitors that are still down. The few seconds of slack make sure
            // the job runs after the window, not on its last tick.
            if ($monitorIds !== []) {
                ReemitDownAlertsAfterDeployWindow::dispatch($monitorIds)->delay($until->copy()->addSeconds(5));
            }
        }

        // Proposed milestone on the site's intervention log. A failure here must not
        // fail the webhook: the smoke tests and the silence window are already set.
        try {
            app(SiteMilestoneService::class)->proposeFromDeploy($deployEvent);
        } catch (Throwable $e) {
            Log::warning('DeployHookController: could not propose a milestone', [
                'deploy_event_id' => $deployEvent->id,
                'error' => $e::class,
            ]);
        }

        Log::info('DeployHookController: deploy event received', [
            'deploy_event_id' => $deployEvent->id,
            'application_id' => $deployEvent->application_id,
        ]);

        return response()->json(['id' => $deployEvent->id], 200);
    }
}
