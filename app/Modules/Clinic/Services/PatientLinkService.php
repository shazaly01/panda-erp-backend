<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientLinkRequest;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ربط ملفات المرضى المفتوحة في الاستقبال بحسابات التطبيق. لا يتم أي ربط دون موافقة الموظف،
 * لأن أفراد الأسرة قد يتشاركون رقم هاتف واحد.
 */
class PatientLinkService
{
    public function requestForMatchingFiles(PatientAccount $account): void
    {
        $subscriber = PhoneNumber::subscriber($account->phone);

        Patient::query()
            ->whereNull('patient_account_id')
            ->whereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') LIKE ?", ['%' . $subscriber])
            ->get(['id', 'phone'])
            ->filter(fn (Patient $patient): bool => PhoneNumber::normalize($patient->phone) === $account->phone)
            ->each(fn (Patient $patient) => PatientLinkRequest::firstOrCreate([
                'patient_account_id' => $account->id,
                'patient_id'         => $patient->id,
            ], ['status' => PatientLinkRequest::PENDING]));
    }

    public function approve(PatientLinkRequest $linkRequest, PatientRelationType $relation, User $reviewer): PatientLinkRequest
    {
        return DB::transaction(function () use ($linkRequest, $relation, $reviewer): PatientLinkRequest {
            $request = $this->lockPending($linkRequest);
            $file = Patient::whereKey($request->patient_id)->lockForUpdate()->first();

            if (! $file || $file->patient_account_id !== null) {
                $this->fail('patient_id', 'ملف المريض غير متاح للربط أو مرتبط بحساب آخر.');
            }

            if ($relation === PatientRelationType::SELF) {
                $this->absorbAppProfile($request, $file, $reviewer);
            }

            $file->update([
                'patient_account_id' => $request->patient_account_id,
                'relation_type'      => $relation,
            ]);

            return $this->close($request, PatientLinkRequest::APPROVED, $reviewer);
        });
    }

    public function reject(PatientLinkRequest $linkRequest, User $reviewer): PatientLinkRequest
    {
        return DB::transaction(fn (): PatientLinkRequest => $this->close(
            $this->lockPending($linkRequest),
            PatientLinkRequest::REJECTED,
            $reviewer
        ));
    }

    /**
     * عند ربط ملف صاحب الحساب نفسه: تنتقل زيارات ومرفقات الملف الذي أنشأه التطبيق إلى ملف العيادة الأصلي،
     * ثم يُؤرشف ملف التطبيق (حذف ناعم). بيانات ملف العيادة لا تتغير.
     */
    private function absorbAppProfile(PatientLinkRequest $request, Patient $file, User $reviewer): void
    {
        $appProfile = Patient::where('patient_account_id', $request->patient_account_id)
            ->where('relation_type', PatientRelationType::SELF->value)
            ->lockForUpdate()
            ->first();

        if (! $appProfile) {
            return;
        }

        if ($appProfile->created_by_user_id !== null) {
            $this->fail('relation_type', 'هذا الحساب مرتبط مسبقاً بملف صاحب الحساب، يرجى اختيار صلة قرابة أخرى.');
        }

        if ($appProfile->gender !== $file->gender) {
            $this->fail('relation_type', 'الجنس مختلف بين الملفين، فقد لا يكونان لنفس الشخص. يرجى المراجعة أو اختيار صلة قرابة أخرى.');
        }

        $visitIds = Visit::withTrashed()->where('patient_id', $appProfile->id)->pluck('id');
        $recordIds = MedicalRecord::withTrashed()->where('patient_id', $appProfile->id)->pluck('id');

        Visit::withTrashed()->whereKey($visitIds)->update(['patient_id' => $file->id]);
        MedicalRecord::withTrashed()->whereKey($recordIds)->update(['patient_id' => $file->id]);
        $appProfile->delete();

        // أثر كامل يسمح بالتراجع اليدوي عند الربط بالخطأ
        Log::info('[Clinic Link] نُقلت بيانات ملف التطبيق إلى ملف العيادة.', [
            'from_patient_id' => $appProfile->id,
            'to_patient_id'   => $file->id,
            'visit_ids'       => $visitIds->all(),
            'record_ids'      => $recordIds->all(),
            'reviewer_id'     => $reviewer->id,
        ]);
    }

    private function lockPending(PatientLinkRequest $linkRequest): PatientLinkRequest
    {
        $request = PatientLinkRequest::whereKey($linkRequest->id)->lockForUpdate()->firstOrFail();

        if ($request->status !== PatientLinkRequest::PENDING) {
            $this->fail('status', 'تمت مراجعة هذا الطلب مسبقاً.');
        }

        return $request;
    }

    private function close(PatientLinkRequest $request, string $status, User $reviewer): PatientLinkRequest
    {
        $request->update([
            'status'              => $status,
            'reviewed_by_user_id' => $reviewer->id,
            'reviewed_at'         => now(),
        ]);

        return $request->fresh(['account', 'patient', 'reviewedBy']);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
