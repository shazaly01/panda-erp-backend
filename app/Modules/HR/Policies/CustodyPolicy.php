<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\Custody;
use Illuminate\Auth\Access\HandlesAuthorization;

class CustodyPolicy
{
    use HandlesAuthorization;

    public function before(User $user, string $ability): ?bool
    {
        if ($user->hasRole('HR Manager')) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('hr.custodies.view')
            || $user->hasPermissionTo('hr.custodies.manage');
    }

    public function view(User $user, Custody $custody): bool
    {
        return $this->viewAny($user)
            || ($user->employee_id !== null && $custody->holdings()->heldBy((int) $user->employee_id)->exists());
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('hr.custodies.create')
            || $user->hasPermissionTo('hr.custodies.manage');
    }

    public function update(User $user, Custody $custody): bool
    {
        return $user->hasPermissionTo('hr.custodies.update')
            || $user->hasPermissionTo('hr.custodies.manage');
    }

    public function delete(User $user, Custody $custody): bool
    {
        return $user->hasPermissionTo('hr.custodies.delete')
            || $user->hasPermissionTo('hr.custodies.manage');
    }

    public function manage(User $user, ?Custody $custody = null): bool
    {
        return $user->hasPermissionTo('hr.custodies.manage');
    }
}
