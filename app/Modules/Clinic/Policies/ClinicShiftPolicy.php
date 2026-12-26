<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Auth\Access\HandlesAuthorization;

class ClinicShiftPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('clinic.shifts.view');
    }

    public function view(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasPermissionTo('clinic.shifts.view')
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('clinic.shifts.create');
    }

    public function createInCenter(User $user, int $medicalCenterId): bool
    {
        return $user->hasPermissionTo('clinic.shifts.create')
            && ClinicCenterScope::canAccessCenter($user, $medicalCenterId);
    }

    public function update(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasPermissionTo('clinic.shifts.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }

    public function open(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasPermissionTo('clinic.shifts.open')
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }

    public function pause(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasAnyPermission(['clinic.shifts.open', 'clinic.shifts.update'])
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }

    /** «التالي» ينهي زيارة ويستدعي أخرى، فيلزمه الصلاحيتان معاً. */
    public function next(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasPermissionTo('clinic.visits.call_next')
            && $user->hasPermissionTo('clinic.visits.complete')
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }

    public function close(User $user, ClinicShift $clinicShift): bool
    {
        return $user->hasPermissionTo('clinic.shifts.close')
            && ClinicCenterScope::canAccessCenter($user, (int) $clinicShift->medical_center_id);
    }
}