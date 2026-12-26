<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Policies;

use App\Models\User;
use App\Modules\Shareholding\Models\ShareTerms;

class ShareTermsPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.share_terms.view');
    }

    public function view(User $user, ShareTerms $shareTerms): bool
    {
        return $user->hasPermissionTo('shareholding.share_terms.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('shareholding.share_terms.create');
    }

    public function delete(User $user, ShareTerms $shareTerms): bool
    {
        return $user->hasPermissionTo('shareholding.share_terms.delete');
    }
}
