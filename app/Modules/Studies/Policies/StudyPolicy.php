<?php

declare(strict_types=1);

namespace App\Modules\Studies\Policies;

use App\Models\User;
use App\Modules\Studies\Models\Study;

class StudyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('studies.studies.view');
    }

    public function view(User $user, Study $study): bool
    {
        return $user->hasPermissionTo('studies.studies.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('studies.studies.create');
    }

    public function update(User $user, Study $study): bool
    {
        return $user->hasPermissionTo('studies.studies.update');
    }

    public function publish(User $user, Study $study): bool
    {
        return $user->hasPermissionTo('studies.studies.publish');
    }

    public function delete(User $user, Study $study): bool
    {
        return $user->hasPermissionTo('studies.studies.delete');
    }

    public function start(User $user, Study $study): bool
    {
        return $user->hasPermissionTo('studies.studies.start');
    }
}
