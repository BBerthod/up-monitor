<?php

namespace App\Enums;

enum SiteTrackingStatus: string
{
    case TRACKED = 'tracked';
    case PAUSED = 'paused';
    case DROPPED = 'dropped';

    public function label(): string
    {
        return match ($this) {
            self::TRACKED => 'Suivi',
            self::PAUSED => 'En pause',
            self::DROPPED => 'Abandonné',
        };
    }
}
