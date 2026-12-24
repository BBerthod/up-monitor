<?php

namespace App\Policies;

use App\Models\SiteMilestone;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SiteMilestonePolicy
{
    use HandlesAuthorization;

    public function update(User $user, SiteMilestone $milestone): bool
    {
        return $user->team_id === $milestone->team_id;
    }

    public function delete(User $user, SiteMilestone $milestone): bool
    {
        return $user->team_id === $milestone->team_id;
    }
}
