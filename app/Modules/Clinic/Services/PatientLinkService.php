<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Enums\VisitStatus;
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

    /**
     * ملف فتحه الاستقبال أو غيّر رقمه بعد أن سجّل صاحب الرقم في التطبيق.
     */
    public function requestForMatchingAccount(Patient $file): void
    {
        if ($file->patient_account_id !== null) {
            return;
        }

        $phone = PhoneNumber::normalize($file->phone);

        // الرقم تغيّر: الطلب المعلّق لحساب الرقم السابق لم يعد يخص هذا الملف
        PatientLinkRequest::where('patient_id', $file->id)
            ->where('status', PatientLinkRequest::PENDING)
            ->whereDoesntHave('account', fn ($query) => $query->where('phone', $phone))
            ->delete();

        $account = $phone !== '' ? PatientAccount::active()->where('phone', $phone)->first() : null;

        if ($account) {
            PatientLinkRequest::firstOrCreate([
                'patient_account_id' => $account->id,
                'patient_id'         => $file->id,
            ], ['status' => PatientLinkRequest::PENDING]);
        }
    }

    /** يقبل الطلب المعلّق، والمرفوض أيضاً إذا كان رفضه خطأ. */
    public function approve(PatientLinkRequest $linkRequest, PatientRelationType $relation, User $reviewer): PatientLinkRequest
    {
        return DB::transaction(function () use ($linkRequest, $relation, $reviewer): PatientLinkRequest {
            $request = $this->lockRequest($linkRequest, [PatientLinkRequest::PENDING, PatientLinkRequest::REJECTED]);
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
            $this->lockRequest($linkRequest, [PatientLinkRequest::PENDING]),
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

        $this->ensureNoSharedShift($appProfile, $file);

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

    /** بعد الدمج تصبح الزيارتان لمريض واحد، فيدخل في الدور نفسه مرتين. */
    private function ensureNoSharedShift(Patient $appProfile, Patient $file): void
    {
        $openShifts = fn (Patient $patient) => Visit::where('patient_id', $patient->id)
            ->whereNotIn('status', [
                VisitStatus::COMPLETED->value,
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->lockForUpdate()
            ->pluck('clinic_shift_id');

        if ($openShifts($appProfile)->intersect($openShifts($file))->isNotEmpty()) {
            $this->fail('relation_type', 'للملفين حجز في الوردية نفسها. ألغِ أحد الحجزين أولاً ثم اربط الملف.');
        }
    }

    /** @param  array<int, string>  $allowedStatuses */
    private function lockRequest(PatientLinkRequest $linkRequest, array $allowedStatuses): PatientLinkRequest
    {
        $request = PatientLinkRequest::whereKey($linkRequest->id)->lockForUpdate()->firstOrFail();

        if (! in_array($request->status, $allowedStatuses, true)) {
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
