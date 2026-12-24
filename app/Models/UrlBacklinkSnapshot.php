<?php

namespace App\Models;

use App\Models\Traits\LatestPerUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UrlBacklinkSnapshot extends Model
{
    /** @use HasFactory<\Database\Factories\UrlBacklinkSnapshotFactory> */
    use HasFactory, LatestPerUrl;

    protected $guarded = ['id'];

    protected $casts = [
        'link_count' => 'integer',
        'sample' => 'array',
        'captured_at' => 'datetime',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
