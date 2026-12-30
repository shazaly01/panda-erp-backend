<?php

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\SalaryRule;

class SalaryRulePolicy
{
    /**
     * هل يملك صلاحية عرض القواعد؟
     */
    public function viewAny(User $user): bool
    {
        // نموذج العقد ونافذة المدخلات المالية يختاران من القواعد، فيقرؤها من يديرهما دون أن يعدّلها
        return $user->can('hr.settings.manage')
            || $user->can('hr.contracts.manage')
            || $user->can('hr.payroll_inputs.manage');
    }

    public function view(User $user, SalaryRule $salaryRule): bool
    {
        return $user->can('hr.settings.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('hr.settings.manage');
    }

    public function update(User $user, SalaryRule $salaryRule): bool
    {
        return $user->can('hr.settings.manage');
    }

    public function delete(User $user, SalaryRule $salaryRule): bool
    {
        return $user->can('hr.settings.manage');
    }
}
