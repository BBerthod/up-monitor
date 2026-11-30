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

    public static function normalizePath(string $url): string
    {
        $path = str_starts_with($url, '/')
            ? explode('?', explode('#', $url, 2)[0], 2)[0]
            : parse_url($url, PHP_URL_PATH);

        return is_string($path) ? (rtrim($path, '/') ?: '/') : '/';
    }
}
