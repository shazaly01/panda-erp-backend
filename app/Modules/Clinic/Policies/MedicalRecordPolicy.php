<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Enums\MedicalRecordCategory;
use App\Modules\Clinic\Enums\VerificationStatus;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Auth\Access\HandlesAuthorization;

class MedicalRecordPolicy
{
    use HandlesAuthorization;

    public function viewAny(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.medical_records.view');
    }

    public function view(User|PatientAccount $user, MedicalRecord $medicalRecord): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && $this->ownsRecord($user, $medicalRecord);
        }

        $centerId = $medicalRecord->medical_center_id !== null ? (int) $medicalRecord->medical_center_id : null;

        return $user->hasPermissionTo('clinic.medical_records.view')
            && ClinicCenterScope::canAccessCenter($user, $centerId, true);
    }

    public function create(User|PatientAccount $user): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive();
        }

        return $user->hasPermissionTo('clinic.medical_records.create');
    }

    public function createInCenter(User $user, ?int $medicalCenterId): bool
    {
        return $user->hasPermissionTo('clinic.medical_records.create')
            && ClinicCenterScope::canAccessCenter($user, $medicalCenterId, true);
    }

    public function verify(User $user, MedicalRecord $medicalRecord): bool
    {
        $centerId = $medicalRecord->medical_center_id !== null ? (int) $medicalRecord->medical_center_id : null;

        return $user->hasPermissionTo('clinic.medical_records.verify')
            && ClinicCenterScope::canAccessCenter($user, $centerId, true);
    }

    public function download(User|PatientAccount $user, MedicalRecord $medicalRecord): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive() && $this->ownsRecord($user, $medicalRecord);
        }

        $centerId = $medicalRecord->medical_center_id !== null ? (int) $medicalRecord->medical_center_id : null;

        return $user->hasPermissionTo('clinic.medical_records.download')
            && ClinicCenterScope::canAccessCenter($user, $centerId, true);
    }

    public function delete(User|PatientAccount $user, MedicalRecord $medicalRecord): bool
    {
        if ($user instanceof PatientAccount) {
            return $user->isActive()
                && (int) $medicalRecord->uploaded_by_account_id === (int) $user->id
                && $medicalRecord->verification_status === VerificationStatus::PENDING;
        }

        $centerId = $medicalRecord->medical_center_id !== null ? (int) $medicalRecord->medical_center_id : null;

        return $user->hasPermissionTo('clinic.medical_records.delete')
            && ClinicCenterScope::canAccessCenter($user, $centerId, true);
    }

    protected function ownsRecord(PatientAccount $account, MedicalRecord $medicalRecord): bool
    {
        if ($medicalRecord->category === MedicalRecordCategory::VISIT_CARD) {
            return false;
        }

        if ((int) $medicalRecord->uploaded_by_account_id === (int) $account->id) {
            return true;
        }

        $medicalRecord->loadMissing('patient:id,patient_account_id');

        return (int) $medicalRecord->patient?->patient_account_id === (int) $account->id;
    }
}