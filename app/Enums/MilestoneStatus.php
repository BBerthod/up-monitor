<?php

namespace App\Enums;

enum MilestoneStatus: string
{
    case CONFIRMED = 'confirmed';
    case PROPOSED = 'proposed';
}
