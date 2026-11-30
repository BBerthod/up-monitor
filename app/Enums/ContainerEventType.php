<?php

namespace App\Enums;

enum ContainerEventType: string
{
    case OOM = 'oom';
    case CRASH = 'crash';
    case DEPLOY = 'deploy';
    case ROLLBACK = 'rollback';
    case RESTART = 'restart';
    case UNHEALTHY = 'unhealthy';
    case RECOVERED = 'recovered';
}
