<?php

namespace App\Policies;

use App\Models\SiteRecommendation;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SiteRecommendationPolicy
{
    use HandlesAuthorization;

    public function update(User $user, SiteRecommendation $recommendation): bool
    {
        return $user->team_id === $recommendation->team_id;
    }
}
