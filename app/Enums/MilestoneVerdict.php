<?php

namespace App\Enums;

enum MilestoneVerdict: string
{
    case CLEAR = 'clear';
    case WEAK = 'weak';
    case NONE = 'none';
    case UNREADABLE = 'unreadable';
}
