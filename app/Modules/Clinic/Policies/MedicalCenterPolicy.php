<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\PatientAccount;

class MedicalCenterPolicy
{
    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.centers.view');
    }

    public function view(User|PatientAccount $user, MedicalCenter $medicalCenter): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (bool) $medicalCenter->is_active;
        }

        return $user->hasPermissionTo('clinic.centers.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('clinic.centers.create');
    }

    public function update(User $user, MedicalCenter $medicalCenter): bool
    {
        return $user->hasPermissionTo('clinic.centers.update');
    }

    public function delete(User $user, MedicalCenter $medicalCenter): bool
    {
        return $user->hasPermissionTo('clinic.centers.delete');
    }
}