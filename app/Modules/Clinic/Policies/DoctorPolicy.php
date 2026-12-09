<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\PatientAccount;

class DoctorPolicy
{
    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.doctors.view');
    }

    public function view(User|PatientAccount $user, Doctor $doctor): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (bool) $doctor->is_active;
        }

        return $user->hasPermissionTo('clinic.doctors.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('clinic.doctors.create');
    }

    public function update(User $user, Doctor $doctor): bool
    {
        return $user->hasPermissionTo('clinic.doctors.update');
    }

    public function delete(User $user, Doctor $doctor): bool
    {
        return $user->hasPermissionTo('clinic.doctors.delete');
    }
}