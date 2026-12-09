<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\ClinicCenterScope;

class VisitPolicy
{
    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.visits.view');
    }

    public function view(User|PatientAccount $user, Visit $visit): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && $this->ownsVisit($user, $visit);
        }

        return $user->hasPermissionTo('clinic.visits.view')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function create(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.visits.create');
    }

    public function createInCenter(User $user, int $medicalCenterId): bool
    {
        return $user->hasPermissionTo('clinic.visits.create')
            && ClinicCenterScope::canAccessCenter($user, $medicalCenterId);
    }

    public function update(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function confirm(User|PatientAccount $user, Visit $visit): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && $this->ownsVisit($user, $visit);
        }

        return $user->hasPermissionTo('clinic.visits.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function cancel(User|PatientAccount $user, Visit $visit): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && $this->ownsVisit($user, $visit);
        }

        return $user->hasPermissionTo('clinic.visits.cancel')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function checkIn(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.check_in')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function callNext(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.call_next')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function sendToLab(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.send_to_lab')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function readyForReview(User $user, Visit $visit): bool
    {
        return $user->hasAnyPermission(['clinic.visits.update', 'clinic.medical_records.create'])
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function skipLate(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function complete(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.complete')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    public function reorder(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo('clinic.visits.update')
            && ClinicCenterScope::canAccessCenter($user, (int) $visit->medical_center_id);
    }

    protected function ownsVisit(PatientAccount $account, Visit $visit): bool
    {
        if ((int) $visit->booked_by_account_id === (int) $account->id) {
            return true;
        }

        $visit->loadMissing('patient:id,patient_account_id');

        return (int) $visit->patient?->patient_account_id === (int) $account->id;
    }
}