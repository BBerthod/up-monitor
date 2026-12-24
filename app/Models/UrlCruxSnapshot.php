<?php

namespace App\Models;

use App\Models\Traits\LatestPerUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UrlCruxSnapshot extends Model
{
    /** @use HasFactory<\Database\Factories\UrlCruxSnapshotFactory> */
    use HasFactory, LatestPerUrl;

    protected $guarded = ['id'];

    protected $casts = [
        'has_data' => 'boolean',
        'lcp_ms' => 'integer',
        'inp_ms' => 'integer',
        'cls' => 'decimal:3',
        'fcp_ms' => 'integer',
        'ttfb_ms' => 'integer',
        'collection_period_end' => 'date',
        'captured_at' => 'datetime',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
