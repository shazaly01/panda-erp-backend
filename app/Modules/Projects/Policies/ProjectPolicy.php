<?php

declare(strict_types=1);

namespace App\Modules\Projects\Policies;

use App\Models\User;
use App\Modules\Projects\Models\Project;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('projects.projects.view');
    }

    public function view(User $user, Project $project): bool
    {
        return $user->hasPermissionTo('projects.projects.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('projects.projects.create');
    }

    public function update(User $user, Project $project): bool
    {
        return $user->hasPermissionTo('projects.projects.update');
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->hasPermissionTo('projects.projects.delete');
    }
}
