<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PageRevenueDaily extends Model
{
    /** @use HasFactory<\Database\Factories\PageRevenueDailyFactory> */
    use HasFactory;

    protected $table = 'page_revenue_daily';

    protected $guarded = ['id'];

    protected $casts = [
        'day' => 'date',
        'sessions' => 'integer',
        'key_events' => 'integer',
        'total_revenue' => 'decimal:4',
        'ad_revenue' => 'decimal:4',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
