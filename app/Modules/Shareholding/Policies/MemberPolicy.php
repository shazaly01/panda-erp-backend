<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\Member;

class MemberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.members.view');
    }

    public function view(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('shareholding.members.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.members.create');
    }

    public function update(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('shareholding.members.update');
    }

    public function delete(User $user, Member $member): bool
    {
        return $user->hasPermissionTo('shareholding.members.delete');
    }

    public function import(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.members.import');
    }
}
