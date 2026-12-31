<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Policies;

use App\Models\User;
use App\Modules\Loyalty\Models\Segment;

class SegmentPolicy
{
    /**
     * القائمة يحتاجها أيضاً من يضيف عضواً أو ينقله ومن يوجّه عرضاً إلى شريحة
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.segments.view')
            || $user->hasPermissionTo('loyalty.members.view')
            || $user->hasPermissionTo('loyalty.members.create')
            || $user->hasPermissionTo('loyalty.offers.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.segments.create');
    }

    public function update(User $user, Segment $segment): bool
    {
        return $user->hasPermissionTo('loyalty.segments.update');
    }

    public function delete(User $user, Segment $segment): bool
    {
        return $user->hasPermissionTo('loyalty.segments.delete');
    }
}
