<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\AdSenseOAuthException;
use App\Http\Controllers\Controller;
use App\Models\AdSenseOAuthConnection;
use App\Services\AdSenseOAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Connects the admin's team to an AdSense account through OAuth 2.0.
 *
 * Reserved to admins by the `admin` middleware. The connection belongs to the
 * admin's own team, like every other admin action in Up.
 */
class AdSenseConnectionController extends Controller
{
    private const STATE_SESSION_KEY = 'adsense_oauth_state';

    private const STATE_LIFETIME_MINUTES = 10;

    public function __construct(private readonly AdSenseOAuthService $oauth) {}

    public function show(Request $request): Response
    {
        $teamId = $this->teamId($request);
        $configuredAccountId = config('services.adsense.account_id');
        $configuredAccountId = filled($configuredAccountId) ? Str::after((string) $configuredAccountId, 'accounts/') : null;

        $connection = AdSenseOAuthConnection::where('team_id', $teamId)->first();
        $accounts = null;
        $accountsError = null;

        if ($connection?->isActive() && $this->oauth->isConfigured()) {
            try {
                $accounts = $this->oauth->listAccounts($teamId);
            } catch (AdSenseOAuthException $e) {
                $accountsError = $e->getMessage();
            }

            // Listing may have refreshed the token and changed the status.
            $connection->refresh();
        }

        $accountCheck = null;
        if ($accounts !== null && $configuredAccountId !== null) {
            $accountCheck = in_array($configuredAccountId, array_column($accounts, 'id'), true) ? 'found' : 'missing';
        }

        $connection?->loadMissing('connectedBy:id,name');

        return Inertia::render('Admin/AdSense/Index', [
            'configured' => $this->oauth->isConfigured(),
            'redirectUri' => $this->oauth->redirectUri(),
            'connection' => $connection === null ? null : [
                'status' => $connection->status,
                'google_email' => $connection->google_email,
                'connected_at' => $connection->connected_at?->toIso8601String(),
                'connected_by' => $connection->connectedBy?->name,
                'last_refreshed_at' => $connection->last_refreshed_at?->toIso8601String(),
                'last_error' => $connection->last_error,
                'last_error_at' => $connection->last_error_at?->toIso8601String(),
            ],
            'accountId' => $configuredAccountId,
            'accounts' => $accounts,
            'accountsError' => $accountsError,
            'accountCheck' => $accountCheck,
        ]);
    }

    public function connect(Request $request): SymfonyResponse
    {
        $teamId = $this->teamId($request);

        if (! $this->oauth->isConfigured()) {
            return redirect()->route('admin.adsense.show')
                ->with('error', 'Set ADSENSE_OAUTH_CLIENT_ID and ADSENSE_OAUTH_CLIENT_SECRET first.');
        }

        $state = Str::random(64);

        $request->session()->put(self::STATE_SESSION_KEY, [
            'value' => $state,
            'user_id' => $request->user()->id,
            'team_id' => $teamId,
            'expires_at' => now()->addMinutes(self::STATE_LIFETIME_MINUTES)->getTimestamp(),
        ]);

        // An external redirect: Inertia turns it into a full page visit.
        return Inertia::location($this->oauth->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $teamId = $this->teamId($request);

        // Single use: pulled before any check so a replayed state always fails.
        $stored = $request->session()->pull(self::STATE_SESSION_KEY);
        $state = $request->query('state');

        if (! is_array($stored)
            || ! is_string($state)
            || ! is_string($stored['value'] ?? null)
            || ! hash_equals($stored['value'], $state)
            || ($stored['user_id'] ?? null) !== $request->user()->id
            || ($stored['team_id'] ?? null) !== $teamId
            || (int) ($stored['expires_at'] ?? 0) < now()->getTimestamp()) {
            Log::warning('AdSense OAuth: callback state rejected', ['user_id' => $request->user()->id]);

            return $this->backWith('error', 'The AdSense connection request expired or was not started from this session. Try again.');
        }

        $error = $request->query('error');
        if (is_string($error) && $error !== '') {
            $code = preg_replace('/[^a-z_]/', '', strtolower(Str::limit($error, 64, '')));

            return $this->backWith('error', "Google did not grant access ({$code}).");
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '' || strlen($code) > 2048) {
            return $this->backWith('error', 'Google returned no authorization code.');
        }

        try {
            $connection = $this->oauth->connect($teamId, $request->user(), $code);
        } catch (AdSenseOAuthException $e) {
            Log::warning('AdSense OAuth: connection failed', ['team_id' => $teamId, 'error' => $e->getMessage()]);

            return $this->backWith('error', $e->getMessage());
        }

        return $this->backWith('success', $connection->google_email
            ? "AdSense connected as {$connection->google_email}."
            : 'AdSense connected.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $disconnected = $this->oauth->disconnect($this->teamId($request));

        return $disconnected
            ? $this->backWith('success', 'AdSense disconnected.')
            : $this->backWith('warning', 'AdSense was not connected.');
    }

    private function teamId(Request $request): int
    {
        $teamId = $request->user()->team_id;

        // The connection belongs to a team: an admin without one has nothing to connect.
        abort_if($teamId === null, 403);

        return (int) $teamId;
    }

    private function backWith(string $level, string $message): RedirectResponse
    {
        return redirect()->route('admin.adsense.show')->with($level, $message);
    }
}
