<?php

namespace App\Policies;

use App\Models\Heartbeat;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class HeartbeatPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->team_id !== null;
    }

    public function create(User $user): bool
    {
        return $user->team_id !== null;
    }

    public function update(User $user, Heartbeat $heartbeat): bool
    {
        return $user->team_id === $heartbeat->team_id;
    }

    public function delete(User $user, Heartbeat $heartbeat): bool
    {
        return $user->team_id === $heartbeat->team_id;
    }
}
