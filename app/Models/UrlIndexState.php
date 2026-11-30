<?php

namespace App\Models;

use App\Models\Traits\LatestPerUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UrlIndexState extends Model
{
    /** @use HasFactory<\Database\Factories\UrlIndexStateFactory> */
    use HasFactory, LatestPerUrl;

    protected $guarded = ['id'];

    protected $casts = [
        'last_crawl_at' => 'datetime',
        'inspected_at' => 'datetime',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
