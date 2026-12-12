<?php

declare(strict_types=1);

namespace App\Modules\Sales\Policies;

use App\Models\User;
use App\Modules\Sales\Models\PosTable;

class PosTablePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('sales.pos.access')
            || $user->hasPermissionTo('sales.terminals.view');
    }

    public function view(User $user, PosTable $posTable): bool
    {
        return $user->hasPermissionTo('sales.pos.access')
            || $user->hasPermissionTo('sales.terminals.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('sales.terminals.update')
            || $user->hasPermissionTo('sales.terminals.create');
    }

    public function update(User $user, PosTable $posTable): bool
    {
        return $user->hasPermissionTo('sales.terminals.update');
    }

    public function delete(User $user, PosTable $posTable): bool
    {
        return $user->hasPermissionTo('sales.terminals.update')
            || $user->hasPermissionTo('sales.terminals.delete');
    }

    /**
     * صلاحية فتح طاولة أو إضافة أصناف إليها من شاشة الكاشير
     */
    public function assignOrder(User $user, PosTable $posTable): bool
    {
        $hasAccess = $user->hasPermissionTo('sales.pos.access')
            && (
                $user->hasPermissionTo('sales.invoices.create')
                || $user->hasPermissionTo('sales.pos.quick_sale')
            );

        if (! $hasAccess) {
            return false;
        }

        $terminal = $posTable->terminal;

        return $terminal !== null
            && $terminal->is_active
            && $terminal->isUserAllowed((int) $user->id);
    }

    /**
     * صلاحية نقل طلب طاولة مفتوحة إلى طاولة أخرى
     */
    public function transferOrder(User $user, PosTable $posTable): bool
    {
        $hasAccess = $user->hasPermissionTo('sales.pos.change_table')
            || (
                $user->hasPermissionTo('sales.pos.access')
                && $user->hasPermissionTo('sales.invoices.update')
            );

        if (! $hasAccess) {
            return false;
        }

        $terminal = $posTable->terminal;

        return $terminal !== null
            && $terminal->is_active
            && $terminal->isUserAllowed((int) $user->id);
    }
}
