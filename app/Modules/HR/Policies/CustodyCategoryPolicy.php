<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Models\User;
use App\Modules\HR\Models\CustodyCategory;
use Illuminate\Auth\Access\HandlesAuthorization;

class CustodyCategoryPolicy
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
        return $user->hasPermissionTo('hr.custody_categories.view')
            || $user->hasPermissionTo('hr.custody_categories.manage')
            || $user->hasPermissionTo('hr.custodies.view');
    }

    public function view(User $user, CustodyCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('hr.custody_categories.manage');
    }

    public function update(User $user, CustodyCategory $category): bool
    {
        return $user->hasPermissionTo('hr.custody_categories.manage');
    }

    public function delete(User $user, CustodyCategory $category): bool
    {
        return $user->hasPermissionTo('hr.custody_categories.manage');
    }
}
