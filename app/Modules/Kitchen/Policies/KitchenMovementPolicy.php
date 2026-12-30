<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Policies;

use App\Models\User;
use App\Modules\Kitchen\Models\KitchenMovement;

class KitchenMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.movements.create') || $user->hasPermissionTo('kitchen.reports.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.movements.create');
    }

    public function delete(User $user, KitchenMovement $movement): bool
    {
        return $user->hasPermissionTo('kitchen.movements.delete');
    }
}
