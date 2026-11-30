<?php

namespace App\Services\Containers;

use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Links each Docker service of a server to the Site it serves.
 *
 * `sites.dokploy_app_id` holds Dokploy's internal id (applicationId or
 * composeId), never the service name, so it cannot be compared with the
 * container name directly. `GET /api/project.all` does not carry the name
 * either, so each site is resolved on its own: `application.one` /
 * `compose.one` return `appName`, which is the Swarm service name of an
 * application and the Compose project name of a compose stack.
 *
 * Those responses hold far more than the name (environment variables among
 * them): only the `appName` string is read, and only that string is cached
 * (1 h, one entry per id). A failed lookup is never cached.
 *
 * Runs from the `containers:link-sites` command, never from the 60 s snapshot
 * ingestion path. Like DokployRepoResolver it never throws. A site whose
 * lookup failed (or when the API is not configured) is "unknown for this
 * pass": the containers currently linked to it keep their link.
 */
class ContainerSiteLinker
{
    private const CACHE_TTL = 3600;

    /**
     * @return int Number of active containers of the server linked to a site after this pass.
     */
    public function link(Server $server): int
    {
        $sites = Site::withoutGlobalScopes()
            ->where('team_id', $server->team_id)
            ->where('server_id', $server->id)
            ->whereNotNull('dokploy_app_id')
            ->where('dokploy_app_id', '!=', '')
            ->orderBy('id')
            ->get();

        /** @var array<int, array{kind: string, name: string}> $resolved siteId => matcher */
        $resolved = [];
        foreach ($sites as $site) {
            $match = $this->resolve($site);
            if ($match !== null) {
                $resolved[$site->id] = $match;
            }
        }
        $unknown = $sites->pluck('id')->diff(array_keys($resolved))->flip();

        $containers = ServerContainer::where('server_id', $server->id)
            ->active()
            ->where('site_link_manual', false)
            ->get();

        $linked = 0;
        foreach ($containers as $container) {
            $siteId = $this->matchingSiteId($container, $resolved);

            // No resolved site matches: drop the link, unless its site could not
            // be resolved this pass (then we cannot tell whether it is still right).
            if ($siteId === null && $container->site_id !== null && $unknown->has($container->site_id)) {
                $siteId = $container->site_id;
            }

            if ($container->site_id !== $siteId) {
                $container->site_id = $siteId;
                $container->save();
            }
            if ($siteId !== null) {
                $linked++;
            }
        }

        // Manually linked containers count as linked but are never modified.
        return $linked + ServerContainer::where('server_id', $server->id)
            ->active()->where('site_link_manual', true)->whereNotNull('site_id')->count();
    }

    /**
     * @param  array<int, array{kind: string, name: string}>  $resolved
     */
    private function matchingSiteId(ServerContainer $container, array $resolved): ?int
    {
        foreach ($resolved as $siteId => $match) {
            if ($match['kind'] === 'application' && $container->kind === 'swarm' && $container->name === $match['name']) {
                return $siteId;
            }
            if ($match['kind'] === 'compose' && $container->kind === 'compose' && $container->project === $match['name']) {
                return $siteId;
            }
        }

        return null;
    }

    /**
     * Resolve the site's Dokploy id to what its containers are called.
     * An untyped site tries `application.one`, then `compose.one`.
     *
     * @return array{kind: string, name: string}|null null = unknown for this pass
     */
    private function resolve(Site $site): ?array
    {
        $id = (string) $site->dokploy_app_id;
        $kinds = match ($site->dokploy_resource_type) {
            'application' => ['application'],
            'compose' => ['compose'],
            default => ['application', 'compose'],
        };

        foreach ($kinds as $kind) {
            $name = $this->appName($kind, $id);
            if ($name !== null) {
                return ['kind' => $kind, 'name' => $name];
            }
        }

        return null;
    }

    /**
     * Read `appName` (and nothing else) from application.one / compose.one.
     */
    private function appName(string $kind, string $id): ?string
    {
        $cacheKey = "dokploy:app-name:{$kind}:{$id}";
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $token = config('services.dokploy.api_token');
        $baseUrl = config('services.dokploy.base_url');

        if (empty($token) || empty($baseUrl)) {
            Log::debug('ContainerSiteLinker: Dokploy api_token or base_url not configured, skipping');

            return null;
        }

        [$endpoint, $param] = $kind === 'compose' ? ['compose.one', 'composeId'] : ['application.one', 'applicationId'];

        try {
            $response = Http::timeout(15)
                ->withHeaders(['x-api-key' => $token])
                ->get("{$baseUrl}/api/{$endpoint}", [$param => $id]);

            if (! $response->successful()) {
                Log::debug('ContainerSiteLinker: lookup failed', ['endpoint' => $endpoint, 'status' => $response->status()]);

                return null;
            }

            $name = $response->json('appName');
        } catch (\Throwable $e) {
            Log::debug('ContainerSiteLinker: exception during lookup', ['endpoint' => $endpoint, 'error' => $e::class]);

            return null;
        }

        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        Cache::put($cacheKey, $name, self::CACHE_TTL);

        return $name;
    }
}
