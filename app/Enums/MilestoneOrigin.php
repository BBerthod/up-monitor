<?php

namespace App\Enums;

enum MilestoneOrigin: string
{
    case MANUAL = 'manual';
    case DEPLOY = 'deploy';
    case MONITOR = 'monitor';
    case IMPORT = 'import';
}
