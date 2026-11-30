<?php

namespace App\Enums;

/** Three-step scale shared by a recommendation's impact and effort. */
enum RecommendationLevel: string
{
    case HIGH = 'high';
    case MEDIUM = 'medium';
    case LOW = 'low';
}
