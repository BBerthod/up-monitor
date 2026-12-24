<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One week of Bing figures for one page of a site. No team_id: the team is
 * read through the site, so callers check access on the site first.
 */
class BingPageStat extends Model
{
    use HasFactory;

    protected $fillable = [
        'site_id',
        'page',
        'page_hash',
        'week',
        'clicks',
        'impressions',
        'avg_click_position',
        'avg_impression_position',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'week' => 'date',
        'clicks' => 'integer',
        'impressions' => 'integer',
        'avg_click_position' => 'float',
        'avg_impression_position' => 'float',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
