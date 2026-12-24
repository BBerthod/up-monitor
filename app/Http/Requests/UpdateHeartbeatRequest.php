<?php

namespace App\Http\Requests;

class UpdateHeartbeatRequest extends StoreHeartbeatRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('heartbeat'));
    }
}
