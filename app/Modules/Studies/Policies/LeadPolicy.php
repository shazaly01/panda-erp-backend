<?php

declare(strict_types=1);

namespace App\Modules\Studies\Policies;

use App\Models\User;

/**
 * طلبات البدء وعمولات الموردين
 */
class LeadPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('studies.requests.view');
    }

    public function update(User $user): bool
    {
        return $user->hasPermissionTo('studies.requests.manage');
    }
}
