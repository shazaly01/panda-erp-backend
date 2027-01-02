<?php

declare(strict_types=1);

namespace App\Modules\Studies\Policies;

use App\Models\User;

/**
 * إشعارات التطبيق وإعداداته
 */
class StudiesAppPolicy
{
    public function notify(User $user): bool
    {
        return $user->hasPermissionTo('studies.app.notify');
    }

    public function settings(User $user): bool
    {
        return $user->hasPermissionTo('studies.app.settings');
    }
}
