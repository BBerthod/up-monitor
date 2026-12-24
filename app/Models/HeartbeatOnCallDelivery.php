<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HeartbeatOnCallDelivery extends Model
{
    protected $table = 'heartbeat_oncall_deliveries';

    protected $guarded = [];

    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
