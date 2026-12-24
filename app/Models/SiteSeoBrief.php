<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteSeoBrief extends Model
{
    /** @use HasFactory<\Database\Factories\SiteSeoBriefFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'money_pages' => 'array',
        'focus_topics' => 'array',
        'known_competitors' => 'array',
        'brand_terms' => 'array',
        'keyword_seeding' => 'boolean',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
