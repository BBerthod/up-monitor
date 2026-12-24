<?php

namespace App\Enums;

enum RecommendationKind: string
{
    case PROBLEM = 'problem';
    case ACTION = 'action';
    case OPPORTUNITY = 'opportunity';
}
