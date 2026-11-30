<?php

namespace App\Support;

use Carbon\CarbonInterface;

class AlertDuration
{
    public static function format(CarbonInterface $start, ?CarbonInterface $end = null): string
    {
        $minutes = max(0, (int) $start->diffInMinutes($end ?? now()));
        $hours = intdiv($minutes, 60);

        if ($hours >= 24) {
            return intdiv($hours, 24).' j '.($hours % 24).' h';
        }

        return $hours > 0 ? $hours.' h' : $minutes.' min';
    }
}
