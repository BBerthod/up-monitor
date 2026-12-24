<?php

namespace App\Enums;

enum MilestoneCategory: string
{
    case CONTENT = 'content';
    case TECHNICAL = 'technical';
    case LINKING = 'linking';
    case STRUCTURE = 'structure';
    case PERFORMANCE = 'performance';
    case MONETIZATION = 'monetization';
    case MIGRATION = 'migration';
    case GOOGLE = 'google';
    case OBSERVATION = 'observation';
    case OTHER = 'other';
}
