<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Policies;

use App\Models\User;
use App\Modules\Kitchen\Models\Cook;

class CookPolicy
{
    /**
     * القائمة يحتاجها أيضاً من يسلّم الورديات ومن يفلتر التقارير بالطباخ
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.cooks.view')
            || $user->hasPermissionTo('kitchen.shifts.handover')
            || $user->hasPermissionTo('kitchen.reports.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.cooks.create');
    }

    public function update(User $user, Cook $cook): bool
    {
        return $user->hasPermissionTo('kitchen.cooks.update');
    }

    public function delete(User $user, Cook $cook): bool
    {
        return $user->hasPermissionTo('kitchen.cooks.delete');
    }
}
