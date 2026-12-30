<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Models\EmployeeAction;

/**
 * صلاحيات الإجراءات الوظيفية. منع الموظف من اعتماد قرار يخصه يُفحص داخل الخدمة، لأنه يسري على الجميع.
 */
class EmployeeActionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('hr.employee_actions.view');
    }

    public function view(User $user, EmployeeAction $action): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('hr.employee_actions.create');
    }

    /**
     * الاعتماد والرفض والتنفيذ
     */
    public function approve(User $user): bool
    {
        return $user->hasPermissionTo('hr.employee_actions.approve');
    }

    /**
     * يلغي المعتمِد أي قرار، ويسحب مسجّل القرار طلبه قبل اعتماده
     */
    public function cancel(User $user, EmployeeAction $action): bool
    {
        return $this->approve($user)
            || ($action->status === EmployeeActionStatus::Pending && $action->created_by === $user->id && $this->create($user));
    }
}
