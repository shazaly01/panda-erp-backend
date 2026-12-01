<?php

declare(strict_types=1);

namespace App\Modules\Sales\Policies;

use App\Models\User;
use App\Modules\Sales\Models\PosTerminal;

class PosTerminalPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('sales.terminals.view');
    }

    public function view(User $user, PosTerminal $posTerminal): bool
    {
        return $user->hasPermissionTo('sales.terminals.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('sales.terminals.create');
    }

    public function update(User $user, PosTerminal $posTerminal): bool
    {
        return $user->hasPermissionTo('sales.terminals.update');
    }

    public function delete(User $user, PosTerminal $posTerminal): bool
    {
        return $user->hasPermissionTo('sales.terminals.delete');
    }

    /**
     * صلاحية استعراض نقاط البيع المتاحة للمستخدم عند فتح الوردية أو الدخول لشاشة الكاشير
     */
    public function accessAvailable(User $user): bool
    {
        return $user->hasPermissionTo('sales.pos.access')
            || $user->hasPermissionTo('sales.shifts.open')
            || $user->hasPermissionTo('sales.terminals.view');
    }

    /**
     * صلاحية جلب كتالوج الأصناف والتصنيفات الخاص بنقطة بيع محددة
     */
    public function viewCatalog(User $user, PosTerminal $posTerminal): bool
    {
        $hasAccess = $user->hasPermissionTo('sales.pos.access')
            || $user->hasPermissionTo('sales.terminals.view');

        return $hasAccess
            && $posTerminal->is_active
            && $posTerminal->isUserAllowed((int) $user->id);
    }
}