<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\ShareSubscription;

class ShareSubscriptionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.subscriptions.view');
    }

    public function view(User $user, ShareSubscription $shareSubscription): bool
    {
        return $user->hasPermissionTo('shareholding.subscriptions.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.subscriptions.create');
    }

    public function pay(User $user, ShareSubscription $shareSubscription): bool
    {
        return $user->hasPermissionTo('shareholding.subscriptions.pay');
    }

    public function cancel(User $user, ShareSubscription $shareSubscription): bool
    {
        return $user->hasPermissionTo('shareholding.subscriptions.cancel');
    }
}
