<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\SurplusDistribution;

class SurplusDistributionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.view');
    }

    public function view(User $user, SurplusDistribution $surplusDistribution): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.create');
    }

    public function delete(User $user, SurplusDistribution $surplusDistribution): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.create');
    }

    public function approve(User $user, SurplusDistribution $surplusDistribution): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.approve');
    }

    public function cancel(User $user, SurplusDistribution $surplusDistribution): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.cancel');
    }

    public function pay(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.distributions.pay');
    }
}
