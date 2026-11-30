<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiReferralDaily extends Model
{
    use HasFactory;

    protected $table = 'ai_referral_daily';

    protected $fillable = ['site_id', 'day', 'source', 'sessions', 'engaged_sessions', 'conversions', 'landing_pages'];

    protected $casts = [
        'day' => 'date',
        'sessions' => 'integer',
        'engaged_sessions' => 'integer',
        'conversions' => 'integer',
        'landing_pages' => 'array',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
