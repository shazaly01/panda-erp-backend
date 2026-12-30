<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\LeaveRequest;
use Illuminate\Auth\Access\HandlesAuthorization;

class LeaveRequestPolicy
{
    use HandlesAuthorization;

    /**
     * استثناء للمدير العام (تخطي جميع الفحوصات إذا كان يملك صلاحية الإدارة المطلقة)
     */
    public function before(User $user, $ability)
    {
        if ($user->hasRole('HR Manager')) {
            return true;
        }
    }

    /**
     * هل يرى إجازات كل الموظفين؟ غيره يرى ما يخصه وحده
     */
    public function viewAll(User $user): bool
    {
        return $user->hasPermissionTo('hr.leaves.view') || $user->hasPermissionTo('hr.leaves.manage');
    }

    /**
     * هل يمكن للمستخدم عرض قائمة الإجازات؟
     * نعم، إذا كان موظف HR أو إذا كان يريد عرض قائمة إجازاته الشخصية
     */
    public function viewAny(User $user): bool
    {
        return $this->viewAll($user) || $user->hasPermissionTo('hr.leaves.request');
    }

    /**
     * هل يمكن للمستخدم عرض طلب إجازة محدد؟
     */
    public function view(User $user, LeaveRequest $leaveRequest): bool
    {
        // يمكنه المشاهدة إذا كان موظف HR، أو إذا كان هذا الطلب يخصه هو شخصياً
        return $this->viewAll($user) || $user->employee_id === $leaveRequest->employee_id;
    }

    /**
     * هل يمكن للمستخدم إنشاء طلب إجازة؟
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('hr.leaves.request') || $user->hasPermissionTo('hr.leaves.manage');
    }

    /**
     * هل يمكن للمستخدم تعديل طلب إجازة؟
     */
    public function update(User $user, LeaveRequest $leaveRequest): bool
    {
        // المعلّق فقط: يعدّله صاحبه أو من يدير الإجازات
        return $leaveRequest->status === 'pending'
            && ($user->hasPermissionTo('hr.leaves.manage') || $user->employee_id === $leaveRequest->employee_id);
    }

    /**
     * هل يمكن للمستخدم حذف طلب إجازة؟
     */
    public function delete(User $user, LeaveRequest $leaveRequest): bool
    {
        // المعلّق فقط: يلغيه صاحبه أو من يدير الإجازات، وما اتُّخذ فيه قرار لا يُلغى
        return $leaveRequest->status === 'pending'
            && ($user->hasPermissionTo('hr.leaves.manage') || $user->employee_id === $leaveRequest->employee_id);
    }

    /**
     * هل يمكن للمستخدم اعتماد أو رفض طلب إجازة؟
     */
    public function approve(User $user, LeaveRequest $leaveRequest): bool
    {
        return $user->hasPermissionTo('hr.leaves.approve');
    }
}
