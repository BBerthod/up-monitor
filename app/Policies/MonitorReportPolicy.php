<?php

namespace App\Policies;

use App\Models\MonitorReport;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class MonitorReportPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->team_id !== null;
    }

    public function view(User $user, MonitorReport $report): bool
    {
        return $user->team_id === $report->team_id;
    }

    public function create(User $user): bool
    {
        return $user->team_id !== null;
    }
}
