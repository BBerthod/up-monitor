<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrackedKeywordDaily extends Model
{
    /** @use HasFactory<\Database\Factories\TrackedKeywordDailyFactory> */
    use HasFactory;

    protected $table = 'tracked_keyword_daily';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'day' => 'date',
        'clicks' => 'integer',
        'impressions' => 'integer',
        'ctr' => 'float',
        'position' => 'float',
    ];

    /** @return BelongsTo<TrackedKeyword, $this> */
    public function trackedKeyword(): BelongsTo
    {
        return $this->belongsTo(TrackedKeyword::class);
    }
}
