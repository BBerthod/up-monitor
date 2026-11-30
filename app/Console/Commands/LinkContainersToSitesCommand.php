<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\Containers\ContainerSiteLinker;
use Illuminate\Console\Command;

class LinkContainersToSitesCommand extends Command
{
    protected $signature = 'containers:link-sites
                            {--server= : Only link the containers of this server id}';

    protected $description = 'Link each Docker service to the site it serves, through the Dokploy app name.';

    public function handle(ContainerSiteLinker $linker): int
    {
        $servers = Server::withoutGlobalScopes()
            ->where('is_active', true)
            ->when($this->option('server') !== null, fn ($q) => $q->whereKey((int) $this->option('server')))
            ->orderBy('id')
            ->get();

        foreach ($servers as $server) {
            $linked = $linker->link($server);
            $this->line("{$server->name}: {$linked} container(s) linked.");
        }

        return self::SUCCESS;
    }
}
