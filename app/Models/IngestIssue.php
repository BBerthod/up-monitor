<?php

namespace App\Models;

use App\Enums\IngestEventLevel;
use App\Enums\IngestEventType;
use App\Enums\IngestIssueStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of ingested events sharing the same fingerprint for one source.
 * Team isolation goes through the source: this model has no team scope of its own.
 */
class IngestIssue extends Model
{
    protected $fillable = [
        'source_id',
        'fingerprint',
        'type',
        'level',
        'title',
        'sample_message',
        'occurrences',
        'first_seen_at',
        'last_seen_at',
        'status',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => IngestEventType::class,
            'level' => IngestEventLevel::class,
            'status' => IngestIssueStatus::class,
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(IngestSource::class, 'source_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(IngestEvent::class, 'issue_id');
    }
}
