<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\InternetVoucher;
use Illuminate\Auth\Access\HandlesAuthorization;

class InternetVoucherPolicy
{
    use HandlesAuthorization;

    /**
     * عرض الأكواد (الكود نفسه يفتح الإنترنت، فلا يراه إلا المخوّل)
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('internet_vouchers.view');
    }

    /**
     * تحديد من يحق له استيراد الأكواد من الإكسيل
     */
    public function import(User $user): bool
    {
        return $user->hasPermissionTo('internet_vouchers.import');
    }

    /**
     * صرف كود يدوياً لموظف
     */
    public function assign(User $user): bool
    {
        return $user->hasPermissionTo('internet_vouchers.assign');
    }
}
