<?php

namespace App\Enums;

enum RecommendationStatus: string
{
    case OPEN = 'open';
    case DONE = 'done';
    case DISMISSED = 'dismissed';
}
