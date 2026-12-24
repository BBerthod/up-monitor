<?php

namespace App\Services;

use App\Exceptions\AdSenseOAuthException;
use App\Models\AdSenseOAuthConnection;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * OAuth 2.0 "web server" flow for the AdSense Management API v2.
 *
 * WHY
 * ───
 * The API does not accept service accounts: with a service-account token,
 * accounts.list answers an empty object and reports:generate answers
 * PERMISSION_DENIED. Reading reports needs a user grant, so an admin connects
 * the AdSense account once and Up keeps the refresh token, encrypted, one per
 * team. Access tokens are minted from it and cached for less than an hour.
 *
 * FAILURE MODES
 * ─────────────
 * invalid_grant means the grant is gone (revoked, password change, or the
 * 7-day expiry of an OAuth app left in Testing). The connection is marked in
 * error and never retried until an admin reconnects. Other failures (network,
 * 5xx) are transient: they are recorded and refreshing pauses for a few
 * minutes so a collection run over many sites does not hammer Google.
 *
 * Nothing here logs or returns a token or a response body.
 */
class AdSenseOAuthService
{
    public const SCOPE = 'https://www.googleapis.com/auth/adsense.readonly';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    private const ACCOUNTS_URL = 'https://adsense.googleapis.com/v2/accounts';

    private const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    /** Margin kept before Google's expiry so a cached token is never used stale. */
    private const EXPIRY_MARGIN_SECONDS = 300;

    private const TRANSIENT_BACKOFF_SECONDS = 300;

    private const ACCOUNTS_CACHE_SECONDS = 600;

    public function isConfigured(): bool
    {
        return filled(config('services.adsense.oauth_client_id'))
            && filled(config('services.adsense.oauth_client_secret'));
    }

    public function redirectUri(): string
    {
        return config('services.adsense.oauth_redirect_uri') ?: route('admin.adsense.callback');
    }

    /**
     * Google consent URL. openid and email give the account address in the
     * id_token; offline + consent guarantee a refresh token on every grant.
     */
    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.adsense.oauth_client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email '.self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchange an authorization code and store the team's connection.
     *
     * @throws AdSenseOAuthException
     */
    public function connect(int $teamId, User $user, string $code): AdSenseOAuthConnection
    {
        if (! $this->isConfigured()) {
            throw new AdSenseOAuthException('The AdSense OAuth client is not configured.');
        }

        try {
            $response = Http::timeout(15)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => config('services.adsense.oauth_client_id'),
                'client_secret' => config('services.adsense.oauth_client_secret'),
                'redirect_uri' => $this->redirectUri(),
            ]);
        } catch (ConnectionException) {
            throw new AdSenseOAuthException('Google could not be reached to exchange the authorization code.');
        }

        if (! $response->successful()) {
            throw new AdSenseOAuthException(sprintf(
                'Google refused the authorization code (HTTP %d%s).',
                $response->status(),
                $this->errorSuffix($response->json('error')),
            ));
        }

        $refreshToken = $response->json('refresh_token');
        $accessToken = $response->json('access_token');

        if (! is_string($refreshToken) || $refreshToken === '' || ! is_string($accessToken) || $accessToken === '') {
            throw new AdSenseOAuthException('Google returned no refresh token. Remove Up from the Google account\'s third-party access, then connect again.');
        }

        $scopes = explode(' ', (string) $response->json('scope'));

        if (! in_array(self::SCOPE, $scopes, true)) {
            throw new AdSenseOAuthException('The AdSense read-only permission was not granted. Connect again and tick it on the consent screen.');
        }

        $email = $this->emailFromIdToken($response->json('id_token'));

        $connection = AdSenseOAuthConnection::updateOrCreate(['team_id' => $teamId], [
            'connected_by' => $user->id,
            'google_email' => $email,
            'refresh_token' => $refreshToken,
            'scopes' => Str::limit(implode(' ', $scopes), 500, ''),
            'status' => AdSenseOAuthConnection::STATUS_ACTIVE,
            'last_error' => null,
            'last_error_at' => null,
            'last_refreshed_at' => now(),
            'connected_at' => now(),
        ]);

        $this->forgetCaches($teamId);
        $this->cacheAccessToken($teamId, $accessToken, $response->json('expires_in'));

        Log::info('AdSense OAuth: account connected', ['team_id' => $teamId, 'user_id' => $user->id]);

        return $connection;
    }

    /**
     * A valid access token for the team, or null when the team has no active
     * connection or the refresh fails. Never throws.
     */
    public function accessTokenForTeam(?int $teamId): ?string
    {
        if ($teamId === null || ! $this->isConfigured()) {
            return null;
        }

        $connection = AdSenseOAuthConnection::where('team_id', $teamId)
            ->where('status', AdSenseOAuthConnection::STATUS_ACTIVE)
            ->first();

        if ($connection === null) {
            return null;
        }

        $cached = Cache::get($this->tokenKey($teamId));

        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget($this->tokenKey($teamId));
            }
        }

        if (Cache::has($this->backoffKey($teamId))) {
            return null;
        }

        return $this->refresh($connection);
    }

    /**
     * Revoke the grant at Google (best effort) and forget the connection.
     */
    public function disconnect(int $teamId): bool
    {
        $connection = AdSenseOAuthConnection::where('team_id', $teamId)->first();

        if ($connection === null) {
            return false;
        }

        try {
            // Inside the try: an undecryptable token skips the revocation, not the deletion.
            $response = Http::timeout(10)->asForm()->post(self::REVOKE_URL, [
                'token' => $connection->refresh_token,
            ]);

            if (! $response->successful()) {
                Log::warning('AdSense OAuth: revocation refused', ['team_id' => $teamId, 'status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('AdSense OAuth: revocation failed', ['team_id' => $teamId, 'error' => $e::class]);
        }

        $connection->delete();
        $this->forgetCaches($teamId);

        Log::info('AdSense OAuth: account disconnected', ['team_id' => $teamId]);

        return true;
    }

    /**
     * Publisher accounts reachable with the team's grant (accounts.list).
     *
     * @return list<array{id: string, display_name: ?string, state: ?string}>
     *
     * @throws AdSenseOAuthException
     */
    public function listAccounts(int $teamId): array
    {
        $cached = Cache::get($this->accountsKey($teamId));

        if (is_array($cached)) {
            return $cached;
        }

        $token = $this->accessTokenForTeam($teamId);

        if ($token === null) {
            throw new AdSenseOAuthException('No usable AdSense access token: see the connection error.');
        }

        try {
            $response = Http::timeout(15)->withToken($token)->get(self::ACCOUNTS_URL, ['pageSize' => 50]);
        } catch (ConnectionException) {
            throw new AdSenseOAuthException('The AdSense API could not be reached.');
        }

        if (! $response->successful()) {
            throw new AdSenseOAuthException(sprintf('AdSense accounts.list failed (HTTP %d).', $response->status()));
        }

        $accounts = [];

        foreach ($response->json('accounts') ?? [] as $account) {
            $name = is_array($account) ? ($account['name'] ?? null) : null;

            if (! is_string($name) || ! str_starts_with($name, 'accounts/')) {
                continue;
            }

            $accounts[] = [
                'id' => Str::after($name, 'accounts/'),
                'display_name' => is_string($account['displayName'] ?? null) ? $account['displayName'] : null,
                'state' => is_string($account['state'] ?? null) ? $account['state'] : null,
            ];
        }

        Cache::put($this->accountsKey($teamId), $accounts, self::ACCOUNTS_CACHE_SECONDS);

        return $accounts;
    }

    private function refresh(AdSenseOAuthConnection $connection): ?string
    {
        $teamId = $connection->team_id;

        try {
            $refreshToken = $connection->refresh_token;
        } catch (DecryptException) {
            // APP_KEY changed without APP_PREVIOUS_KEYS: the grant is unreadable.
            $this->markError($connection, 'The stored refresh token cannot be decrypted (APP_KEY changed?). Reconnect AdSense.');

            return null;
        }

        try {
            $response = Http::timeout(15)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => config('services.adsense.oauth_client_id'),
                'client_secret' => config('services.adsense.oauth_client_secret'),
            ]);
        } catch (ConnectionException) {
            $this->recordTransientFailure($connection, 'Google could not be reached to refresh the access token.');

            return null;
        }

        if (! $response->successful()) {
            $error = $response->json('error');

            if ($error === 'invalid_grant') {
                $this->markError($connection, 'Google rejected the refresh token (invalid_grant): access was revoked or has expired. Reconnect AdSense.');

                return null;
            }

            $this->recordTransientFailure($connection, sprintf(
                'Access token refresh failed (HTTP %d%s).',
                $response->status(),
                $this->errorSuffix($error),
            ));

            return null;
        }

        $accessToken = $response->json('access_token');

        if (! is_string($accessToken) || $accessToken === '') {
            $this->recordTransientFailure($connection, 'Google returned no access token on refresh.');

            return null;
        }

        $updates = [
            'last_refreshed_at' => now(),
            'last_error' => null,
            'last_error_at' => null,
        ];

        // Google does not usually rotate refresh tokens, but keep the new one if it does.
        $rotated = $response->json('refresh_token');
        if (is_string($rotated) && $rotated !== '') {
            $updates['refresh_token'] = $rotated;
        }

        $connection->forceFill($updates)->save();
        $this->cacheAccessToken($teamId, $accessToken, $response->json('expires_in'));

        return $accessToken;
    }

    /**
     * The grant is unusable: stop using it until an admin reconnects.
     */
    private function markError(AdSenseOAuthConnection $connection, string $message): void
    {
        $connection->forceFill([
            'status' => AdSenseOAuthConnection::STATUS_ERROR,
            'last_error' => $message,
            'last_error_at' => now(),
        ])->save();
        $this->forgetCaches($connection->team_id);

        Log::warning('AdSense OAuth: connection marked in error', [
            'team_id' => $connection->team_id,
            'connection_id' => $connection->id,
            'error' => $message,
        ]);
    }

    private function recordTransientFailure(AdSenseOAuthConnection $connection, string $message): void
    {
        $connection->forceFill(['last_error' => $message, 'last_error_at' => now()])->save();
        Cache::put($this->backoffKey($connection->team_id), true, self::TRANSIENT_BACKOFF_SECONDS);

        Log::warning('AdSense OAuth: token refresh failed', [
            'team_id' => $connection->team_id,
            'error' => $message,
        ]);
    }

    private function cacheAccessToken(int $teamId, string $accessToken, mixed $expiresIn): void
    {
        $lifetime = is_numeric($expiresIn) ? (int) $expiresIn : 3600;
        $ttl = min(3600, $lifetime) - self::EXPIRY_MARGIN_SECONDS;

        if ($ttl <= 0) {
            return;
        }

        Cache::put($this->tokenKey($teamId), Crypt::encryptString($accessToken), $ttl);
    }

    /**
     * The account address from the id_token. It comes straight from Google's
     * token endpoint over TLS, so OpenID Connect allows skipping the signature
     * check; issuer and audience are still verified.
     *
     * @throws AdSenseOAuthException
     */
    private function emailFromIdToken(mixed $idToken): ?string
    {
        if (! is_string($idToken) || substr_count($idToken, '.') !== 2) {
            return null;
        }

        $segment = explode('.', $idToken)[1];
        $segment .= str_repeat('=', (4 - strlen($segment) % 4) % 4);
        $claims = json_decode((string) base64_decode(strtr($segment, '-_', '+/'), true), true);

        if (! is_array($claims)) {
            return null;
        }

        $audience = (array) ($claims['aud'] ?? []);

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || ! in_array(config('services.adsense.oauth_client_id'), $audience, true)) {
            throw new AdSenseOAuthException('Google returned an identity token for another client.');
        }

        $email = $claims['email'] ?? null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function errorSuffix(mixed $error): string
    {
        if (! is_string($error) || $error === '') {
            return '';
        }

        return ', '.preg_replace('/[^a-z_]/', '', strtolower(Str::limit($error, 64, '')));
    }

    private function forgetCaches(int $teamId): void
    {
        Cache::forget($this->tokenKey($teamId));
        Cache::forget($this->backoffKey($teamId));
        Cache::forget($this->accountsKey($teamId));
    }

    private function tokenKey(int $teamId): string
    {
        return "adsense-oauth:access-token:{$teamId}";
    }

    private function backoffKey(int $teamId): string
    {
        return "adsense-oauth:backoff:{$teamId}";
    }

    private function accountsKey(int $teamId): string
    {
        return "adsense-oauth:accounts:{$teamId}";
    }
}
