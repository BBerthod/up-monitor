<?php

namespace App\Jobs;

use App\Enums\SmokeTestStatus;
use App\Models\DeployEvent;
use App\Models\Site;
use App\Models\SmokeTestConfig;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DeployPassedNotification;
use App\Services\DeployFailureAlerter;
use App\Support\SafeHttp;
use App\Support\SecretRedactor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

class RunPostDeploySmokeTests implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public array $backoff = [30, 60];

    /**
     * Four 45 s waits (180 s) plus up to five passes of one request per test (up to 30 s
     * each) fit in 600 s, which stays below the redis retry_after (660 s).
     */
    public int $timeout = 600;

    /**
     * Extra passes granted to transient failures (5xx, 404, 503, connection error, timeout).
     * With the 30 s warm-up delay set by DeployHookController, passes run at about t+30,
     * t+75, t+120, t+165 and t+210 s: a ~3.5 minute startup window.
     */
    private const RETRY_PASSES = 4;

    private const RETRY_DELAY_SECONDS = 45;

    public function __construct(public DeployEvent $deployEvent)
    {
        $this->onQueue('monitors');
    }

    public function handle(): void
    {
        // Unattributed events stay pending on multi-team instances; otherwise they
        // only use configs without a team. For attributed events, look up the alias
        // and config in their team using the application id, name or Site's alias.
        $teamId = $this->deployEvent->team_id;

        if ($teamId === null && Team::query()->limit(2)->count() > 1) {
            Log::warning('RunPostDeploySmokeTests: deployment not attributed to a team, smoke tests not run', [
                'deploy_event_id' => $this->deployEvent->id,
                'application_id' => $this->deployEvent->application_id,
            ]);

            return;
        }

        $candidates = [
            $this->deployEvent->application_id,
            $this->deployEvent->application_name,
            Site::withoutGlobalScopes()
                ->where('dokploy_app_id', $this->deployEvent->application_id)
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->orderBy('id')
                ->value('alias'),
        ];

        $config = SmokeTestConfig::query()
            ->when(
                $teamId === null,
                fn ($q) => $q->whereNull('team_id'),
                fn ($q) => $q->forTeam($teamId),
            )
            ->whereIn('application_id', array_filter(array_unique($candidates)))
            ->active()
            ->first();

        if ($config === null) {
            Log::info('RunPostDeploySmokeTests: no active config found, marking as passed', [
                'application_id' => $this->deployEvent->application_id,
            ]);

            $this->deployEvent->update(['smoke_test_status' => SmokeTestStatus::PASSED]);

            return;
        }

        $tests = array_values($config->tests);
        $results = [];
        $attempts = array_fill_keys(array_keys($tests), 0);
        $pending = array_keys($tests);

        for ($pass = 0; $pass <= self::RETRY_PASSES && $pending !== []; $pass++) {
            if ($pass > 0) {
                $this->pause(self::RETRY_DELAY_SECONDS);
            }

            $retry = [];

            foreach ($pending as $index) {
                $attempts[$index]++;
                $results[$index] = $this->runTest($tests[$index]);

                if (! $results[$index]['passed'] && $results[$index]['transient']) {
                    $retry[] = $index;
                }
            }

            $pending = $retry;
        }

        ksort($results);
        $results = array_map(function (array $result, int $index) use ($attempts): array {
            unset($result['transient']);
            $result['attempts'] = $attempts[$index];

            return $result;
        }, $results, array_keys($results));

        $allPassed = ! in_array(false, array_column($results, 'passed'), true);

        $status = $allPassed ? SmokeTestStatus::PASSED : SmokeTestStatus::FAILED;

        $this->deployEvent->update([
            'smoke_test_status' => $status,
            'smoke_test_results' => $results,
        ]);

        Log::info('RunPostDeploySmokeTests: smoke tests completed', [
            'deploy_event_id' => $this->deployEvent->id,
            'application_id' => $this->deployEvent->application_id,
            'status' => $status->value,
            'total' => count($results),
            'failed' => count(array_filter($results, fn ($r) => ! $r['passed'])),
        ]);

        if ($allPassed) {
            $this->notifyAdmins(new DeployPassedNotification($this->deployEvent));
        } else {
            app(DeployFailureAlerter::class)->alert($this->deployEvent);
        }
    }

    protected function pause(int $seconds): void
    {
        Sleep::for($seconds)->seconds();
    }

    private function runTest(array $test): array
    {
        $url = $test['url'];
        $expectedStatus = $test['expected_status'] ?? 200;
        $expectedKeyword = isset($test['expected_keyword']) && $test['expected_keyword'] !== '' ? $test['expected_keyword'] : null;
        $expectedJsonPath = $test['expected_json_path'] ?? null;
        $expectedValue = $test['expected_value'] ?? null;
        $timeoutMs = $test['timeout_ms'] ?? 5000;

        $result = [
            'url' => $url,
            'passed' => false,
            'status_code' => null,
            'response_time_ms' => null,
            'error' => null,
            'transient' => false,
        ];

        try {
            $startedAt = microtime(true);

            $response = SafeHttp::client()->timeout((int) ($timeoutMs / 1000))
                ->get($url);

            $result['response_time_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $result['status_code'] = $response->status();

            // Check status code
            if ($response->status() !== (int) $expectedStatus) {
                $result['error'] = "Expected status {$expectedStatus}, got {$response->status()}";
                // 404 is also transient: Traefik answers it until the new router is registered.
                $result['transient'] = $response->status() >= 500 || $response->status() === 404;

                return $result;
            }

            // Check keyword in body
            if ($expectedKeyword !== null && ! str_contains($response->body(), $expectedKeyword)) {
                $result['error'] = "Keyword '{$expectedKeyword}' not found in response body";

                return $result;
            }

            // Check JSON path value
            if ($expectedJsonPath !== null && $expectedValue !== null) {
                $jsonValue = $this->resolveJsonPath($response->json(), $expectedJsonPath);

                if ($jsonValue !== $expectedValue) {
                    $result['error'] = "JSON path '{$expectedJsonPath}' expected '{$expectedValue}', got '{$jsonValue}'";

                    return $result;
                }
            }

            $result['passed'] = true;
        } catch (Throwable $e) {
            $result['error'] = SecretRedactor::redact($e->getMessage());
            // Connection errors and timeouts are transient; other exceptions are not, nor is
            // a URL refused by SafeHttp (it would be refused again on every pass).
            $result['transient'] = $e instanceof ConnectionException && ! SafeHttp::isRefusal($e);
        }

        return $result;
    }

    /**
     * Resolves a simple JSONPath expression like "$.status" against decoded JSON.
     * Only supports single-level dot-notation ($.key).
     */
    private function resolveJsonPath(mixed $json, string $path): mixed
    {
        if (! is_array($json)) {
            return null;
        }

        // Strip leading "$." and resolve the key
        $key = ltrim($path, '$.');

        return $json[$key] ?? null;
    }

    /**
     * Admins of the deployment's team only. An event without a team only gets here on a
     * single-team instance (see handle()), which keeps notifying every admin.
     */
    private function notifyAdmins(object $notification): void
    {
        $teamId = $this->deployEvent->team_id;
        $admins = User::admin()->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->get();

        $admins->each(function (User $user) use ($notification): void {
            try {
                $user->notify($notification);
            } catch (Throwable $e) {
                Log::error('RunPostDeploySmokeTests: failed to notify admin', [
                    'user_id' => $user->id,
                    'error' => SecretRedactor::redact($e->getMessage()),
                ]);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        Log::error('RunPostDeploySmokeTests job failed', [
            'deploy_event_id' => $this->deployEvent->id,
            'application_id' => $this->deployEvent->application_id,
            'error' => SecretRedactor::redact($e->getMessage()),
        ]);

        // Mark as failed when the job itself fails (not just a smoke test)
        $this->deployEvent->update(['smoke_test_status' => SmokeTestStatus::FAILED]);

        app(DeployFailureAlerter::class)->alert($this->deployEvent);
    }
}
