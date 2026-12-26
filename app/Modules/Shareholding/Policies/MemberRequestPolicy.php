<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\MemberRequest;

class MemberRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.requests.view');
    }

    public function view(User $user, MemberRequest $memberRequest): bool
    {
        return $user->hasPermissionTo('shareholding.requests.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.requests.create');
    }

    public function cancel(User $user, MemberRequest $memberRequest): bool
    {
        return $user->hasPermissionTo('shareholding.requests.create');
    }

    public function decide(User $user, MemberRequest $memberRequest): bool
    {
        return $user->hasPermissionTo('shareholding.requests.decide');
    }

    public function pay(User $user, MemberRequest $memberRequest): bool
    {
        return $user->hasPermissionTo('shareholding.requests.pay');
    }
}
