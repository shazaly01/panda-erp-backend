<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Support\ClinicCenterScope;

class DoctorSchedulePolicy
{
    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.schedules.view');
    }

    public function view(User|PatientAccount $user, DoctorSchedule $doctorSchedule): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && (bool) $doctorSchedule->is_active;
        }

        return $user->hasPermissionTo('clinic.schedules.view')
            && ClinicCenterScope::canAccessCenter($user, (int) $doctorSchedule->medical_center_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('clinic.schedules.create');
    }

    public function createInCenter(User $user, int $medicalCenterId): bool
    {
        return $user->hasPermissionTo('clinic.schedules.create')
            && ClinicCenterScope::canAccessCenter($user, $medicalCenterId);
    }

    public function update(User $user, DoctorSchedule $doctorSchedule): bool
    {
        return $user->hasPermissionTo('clinic.schedules.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $doctorSchedule->medical_center_id);
    }

    public function delete(User $user, DoctorSchedule $doctorSchedule): bool
    {
        return $user->hasPermissionTo('clinic.schedules.delete')
            && ClinicCenterScope::canAccessCenter($user, (int) $doctorSchedule->medical_center_id);
    }
}