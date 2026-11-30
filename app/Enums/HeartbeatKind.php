<?php

namespace App\Enums;

enum HeartbeatKind: string
{
    case CRON = 'cron';
    case BACKUP = 'backup';

    public function label(): string
    {
        return match ($this) {
            self::CRON => 'Cron job',
            self::BACKUP => 'Backup',
        };
    }
}
