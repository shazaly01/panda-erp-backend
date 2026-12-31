<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Policies;

use App\Models\User;
use App\Modules\Loyalty\Models\Member;

class MemberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.members.view');
    }

    public function view(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('loyalty.members.view');
    }

    /**
     * ما يحتاجه الكاشير وقت البيع: معرفة العضو ورصيده وحساب عروضه
     */
    public function serve(User $user): bool
    {
        return $user->hasPermissionTo('sales.invoices.create')
            || $user->hasPermissionTo('loyalty.members.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.members.create');
    }

    public function update(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('loyalty.members.update');
    }

    public function transfer(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('loyalty.members.transfer');
    }

    public function adjustPoints(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('loyalty.members.adjust_points');
    }
}
