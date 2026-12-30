<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;

/**
 * صلاحيات تقييم الأداء. من يقيّم مَن يُحدد من الأقسام وملفات الموظفين داخل الخدمة.
 */
class MonthlyAppraisalPolicy
{
    /**
     * فتح شاشة «تقييم فريقي»
     */
    public function rate(User $user): bool
    {
        return $user->hasPermissionTo('hr.appraisals.rate') || $this->manage($user);
    }

    /**
     * نتائج كل الموظفين
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('hr.appraisals.view') || $this->manage($user);
    }

    /**
     * الإعداد والإقفال وإعادة الفتح والتقييم نيابة عن المشرف
     */
    public function manage(User $user): bool
    {
        return $user->hasPermissionTo('hr.appraisals.manage');
    }
}
