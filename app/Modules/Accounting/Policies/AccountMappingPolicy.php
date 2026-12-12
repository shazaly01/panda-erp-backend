<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Policies;

use App\Models\User;
use App\Modules\Accounting\Models\AccountMapping;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class AccountMappingPolicy
{
    use HandlesAuthorization;

    /**
     * التحقق الآمن من الصلاحية باستخدام Spatie hasPermissionTo
     */
    protected function hasSafePermission(User $user, string $permission): bool
    {
        try {
            return $user->hasPermissionTo($permission, 'api');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /**
     * عرض قائمة مفاتيح الربط المحاسبي (متاح لمستخدمي الربط المحاسبي وإعدادات الرواتب)
     */
    public function viewAny(User $user): bool
    {
        return $this->hasSafePermission($user, 'account_mapping.view')
            || $this->hasSafePermission($user, 'account_mapping.manage')
            || $this->hasSafePermission($user, 'hr.settings.manage');
    }

    /**
     * إنشاء مفتاح ربط محاسبي مخصص جديد
     */
    public function create(User $user): bool
    {
        return $this->hasSafePermission($user, 'account_mapping.manage');
    }

    /**
     * تعديل توجيه حساب لمفتاح قائم
     */
    public function update(User $user, AccountMapping $accountMapping): bool
    {
        return $this->hasSafePermission($user, 'account_mapping.manage');
    }

    /**
     * حذف مفتاح ربط محاسبي مخصص
     */
    public function delete(User $user, AccountMapping $accountMapping): bool
    {
        return $this->hasSafePermission($user, 'account_mapping.manage');
    }
}
