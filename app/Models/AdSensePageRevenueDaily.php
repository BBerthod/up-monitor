<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdSensePageRevenueDaily extends Model
{
    protected $table = 'adsense_page_revenue_daily';

    protected $guarded = ['id'];

    protected $casts = ['day' => 'date', 'estimated_earnings' => 'decimal:4'];
}
