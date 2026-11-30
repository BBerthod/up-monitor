<?php

namespace App\Support\Containers;

use App\Models\ServerContainer;

class ContainerGroup
{
    public const ORDER = ['dokploy', 'databases', 'apps', 'compose'];

    public static function for(ServerContainer $c): string
    {
        if (str_starts_with($c->name, 'dokploy')) {
            return 'dokploy';
        }

        if ($c->kind === 'swarm') {
            foreach (['mysql', 'mariadb', 'postgres', 'redis', 'mongo'] as $prefix) {
                if (str_starts_with($c->name, $prefix)) {
                    return 'databases';
                }
            }

            return 'apps';
        }

        return 'compose';
    }
}
