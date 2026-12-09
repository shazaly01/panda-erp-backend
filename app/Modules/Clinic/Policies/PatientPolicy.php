<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Auth\Access\HandlesAuthorization;

class PatientPolicy
{
    use HandlesAuthorization;

    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.patients.view');
    }

    public function view(User|PatientAccount $user, Patient $patient): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (int) $patient->patient_account_id === (int) $user->id;
        }

        return $user->hasPermissionTo('clinic.patients.view');
    }

    public function create(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.patients.create');
    }

    public function update(User|PatientAccount $user, Patient $patient): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (int) $patient->patient_account_id === (int) $user->id;
        }

        return $user->hasPermissionTo('clinic.patients.update');
    }

    public function delete(User|PatientAccount $user, Patient $patient): bool
    {
        if ($user instanceof PatientAccount) {
            return false;
        }

        return $user->hasPermissionTo('clinic.patients.delete');
    }
}