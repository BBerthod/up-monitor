<?php

namespace App\Enums;

enum MilestoneMetric: string
{
    case CLICKS = 'clicks';
    case IMPRESSIONS = 'impressions';
    case CTR = 'ctr';
    case POSITION = 'position';
    case INDEXING = 'indexing';
    case REVENUE = 'revenue';
}
