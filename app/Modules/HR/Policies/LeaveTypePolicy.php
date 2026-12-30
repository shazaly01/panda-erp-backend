<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\LeaveType;

/**
 * الأنواع تُقرأ لكل من يتعامل مع الإجازات، ويعدّلها من يدير الإجازات
 */
class LeaveTypePolicy
{
    /**
     * تجاوز صلاحيات مدير الموارد البشرية على مستوى الموديول
     */
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('HR Manager') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('hr.leaves.view')
            || $user->hasPermissionTo('hr.leaves.request')
            || $user->hasPermissionTo('hr.leaves.approve')
            || $this->create($user);
    }

    public function view(User $user, LeaveType $leaveType): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('hr.leaves.manage');
    }

    public function update(User $user, LeaveType $leaveType): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, LeaveType $leaveType): bool
    {
        return $this->create($user);
    }
}
