<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A page Google has shown at least once, whatever its volume.
 *
 * One row per (site, page), upserted on every collection run: unlike
 * PageMetric there is no impressions floor and no time series. It exists so
 * ZombiePageService can tell "seen with a few impressions" from "never seen".
 * `site` follows the page_metrics convention (KpiCollector::siteNameFromUrl()).
 */
class SearchSeenPage extends Model
{
    protected $fillable = [
        'site',
        'page',
        'page_hash',
        'impressions',
        'clicks',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'impressions' => 'decimal:2',
        'clicks' => 'decimal:2',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];
}
