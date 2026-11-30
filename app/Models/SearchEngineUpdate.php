<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SearchEngineUpdate extends Model
{
    use HasFactory;

    protected $fillable = ['engine', 'external_id', 'name', 'kind', 'service', 'started_at', 'ended_at', 'source_url'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
}
