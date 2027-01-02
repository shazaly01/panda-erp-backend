<?php

declare(strict_types=1);

namespace App\Modules\Studies\Policies;

use App\Models\User;

/**
 * الأسعار وما تُبنى عليه: البنود والولايات وسعر الدولار
 */
class PricePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('studies.prices.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('studies.prices.manage');
    }

    public function update(User $user): bool
    {
        return $user->hasPermissionTo('studies.prices.manage');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermissionTo('studies.prices.manage');
    }
}
