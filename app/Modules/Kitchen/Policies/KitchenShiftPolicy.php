<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Policies;

use App\Models\User;
use App\Modules\Kitchen\Models\KitchenShift;

class KitchenShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.reports.view');
    }

    public function view(User $user, KitchenShift $shift): bool
    {
        return $user->hasPermissionTo('kitchen.reports.view');
    }

    /**
     * الاستلام والتسليم والجرد
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.shifts.handover');
    }

    public function update(User $user, KitchenShift $shift): bool
    {
        return $user->hasPermissionTo('kitchen.shifts.correct');
    }
}
