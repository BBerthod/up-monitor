<?php

namespace App\Models;

use App\Enums\SearchEngine;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day of search-engine figures for a site. No team_id: the team is read
 * through the site, so callers check access on the site first.
 */
class SeoDaily extends Model
{
    use HasFactory;

    protected $table = 'seo_daily';

    protected $fillable = [
        'site_id',
        'engine',
        'day',
        'clicks',
        'impressions',
        'ctr',
        'position',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'engine' => SearchEngine::class,
        'day' => 'date',
        'clicks' => 'integer',
        'impressions' => 'integer',
        'ctr' => 'float',
        'position' => 'float',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
