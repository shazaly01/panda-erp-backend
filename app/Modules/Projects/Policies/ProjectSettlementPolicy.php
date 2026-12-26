<?php

declare(strict_types=1);

namespace App\Modules\Projects\Policies;

use App\Models\User;
use App\Modules\Projects\Models\ProjectSettlement;

class ProjectSettlementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('projects.settlements.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('projects.settlements.create');
    }

    public function cancel(User $user, ProjectSettlement $settlement): bool
    {
        return $user->hasPermissionTo('projects.settlements.cancel');
    }

    public function pay(User $user): bool
    {
        return $user->hasPermissionTo('projects.settlements.pay');
    }
}
