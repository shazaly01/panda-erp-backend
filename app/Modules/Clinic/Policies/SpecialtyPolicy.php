<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Specialty;

class SpecialtyPolicy
{
    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.specialties.view');
    }

    public function view(User|PatientAccount $user, Specialty $specialty): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (bool) $specialty->is_active;
        }

        return $user->hasPermissionTo('clinic.specialties.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('clinic.specialties.create');
    }

    public function update(User $user, Specialty $specialty): bool
    {
        return $user->hasPermissionTo('clinic.specialties.update');
    }

    public function delete(User $user, Specialty $specialty): bool
    {
        return $user->hasPermissionTo('clinic.specialties.delete');
    }
}