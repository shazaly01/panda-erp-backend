<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\SurplusPolicy;

class SurplusPolicyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.policies.view');
    }

    public function view(User $user, SurplusPolicy $surplusPolicy): bool
    {
        return $user->hasPermissionTo('shareholding.policies.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.policies.create');
    }

    public function delete(User $user, SurplusPolicy $surplusPolicy): bool
    {
        return $user->hasPermissionTo('shareholding.policies.delete');
    }
}
