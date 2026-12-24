<?php

namespace App\Enums;

enum RecommendationStatus: string
{
    case OPEN = 'open';
    case MEASURING = 'measuring';
    case DONE = 'done';
    case DISMISSED = 'dismissed';
}
