<?php

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\OvertimePolicy;

class OvertimePolicyPolicy
{
    /**
     * عرض قائمة السياسات
     */
    public function viewAny(User $user): bool
    {
        // نموذج العقد يختار من هذه القائمة، فيقرؤها من يدير العقود دون أن يعدّلها
        return $user->can('hr.overtime_policies.view') || $user->can('hr.contracts.manage');
    }

    /**
     * عرض سياسة معينة
     */
    public function view(User $user, OvertimePolicy $overtimePolicy): bool
    {
        return $user->can('hr.overtime_policies.view');
    }

    /**
     * إنشاء سياسة جديدة
     */
    public function create(User $user): bool
    {
        return $user->can('hr.overtime_policies.manage');
    }

    /**
     * تعديل سياسة
     */
    public function update(User $user, OvertimePolicy $overtimePolicy): bool
    {
        return $user->can('hr.overtime_policies.manage');
    }

    /**
     * حذف سياسة
     */
    public function delete(User $user, OvertimePolicy $overtimePolicy): bool
    {
        return $user->can('hr.overtime_policies.manage');
    }
}
