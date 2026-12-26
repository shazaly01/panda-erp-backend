<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\VerificationStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientLinkRequest;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * حذف حساب تطبيق المريض نهائياً بطلب منه. الملف الطبي الذي له حجوزات أو مستندات معتمدة سجل للعيادة أيضاً،
 * فيبقى عندها منفصلاً عن الحساب، ويمكن ربطه من جديد بموافقة الاستقبال.
 */
class PatientAccountDeletionService
{
    private const CANCEL_REASON = 'حذف المريض حسابه من التطبيق.';

    public function __construct(
        private readonly ClinicVisitService $visitService
    ) {}

    public function delete(PatientAccount $account): void
    {
        $files = DB::transaction(function () use ($account): Collection {
            PatientAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();

            $cancelled = $this->cancelUpcomingAppVisits($account);
            $files = $this->deleteUnapprovedUploads($account);
            $deletedFiles = $this->deleteUnusedPatientFiles($account);

            // الأجهزة والإشعارات وطلبات الربط تُحذف مع الحساب، والملفات والزيارات الباقية تُفصل عنه (قيود قاعدة البيانات)
            $account->tokens()->delete();
            $account->forceDelete();

            Log::info('[Clinic Account] حذف مريض حسابه من التطبيق.', [
                'account_id'          => $account->id,
                'cancelled_visit_ids' => $cancelled,
                'deleted_patient_ids' => $deletedFiles,
                'deleted_records'     => $files->count(),
            ]);

            return $files;
        });

        // بعد نجاح الحذف فقط: لو فشلت العملية تبقى المستندات كما كانت
        $files->each(fn (MedicalRecord $record) => $this->deleteStoredFile($record));
    }

    /**
     * ما حجزه المريض من التطبيق ولم يحضر إليه بعد. حجوزات الاستقبال تبقى كما هي.
     *
     * @return array<int, int>
     */
    private function cancelUpcomingAppVisits(PatientAccount $account): array
    {
        return Visit::where('booked_by_account_id', $account->id)
            ->where('booking_source', BookingSource::APP->value)
            ->whereNull('booked_by_user_id')
            ->whereIn('status', [VisitStatus::BOOKED->value, VisitStatus::CONFIRMED->value])
            ->whereDate('visit_date', '>=', today()->toDateString())
            ->lockForUpdate()
            ->get()
            ->each(fn (Visit $visit) => $this->visitService->cancel($visit, self::CANCEL_REASON))
            ->modelKeys();
    }

    /** @return Collection<int, MedicalRecord> مستندات رفعها المريض ولم يعتمدها الطبيب، بما فيها ما حذفه بنفسه سابقاً */
    private function deleteUnapprovedUploads(PatientAccount $account): Collection
    {
        return MedicalRecord::withTrashed()
            ->where('uploaded_by_account_id', $account->id)
            ->where('verification_status', '!=', VerificationStatus::APPROVED->value)
            ->lockForUpdate()
            ->get()
            ->each(fn (MedicalRecord $record) => $record->forceDelete());
    }

    /**
     * ملفات فتحها التطبيق ولم تُستخدم في العيادة. الملف القادم من الاستقبال لا يُحذف أبداً.
     *
     * @return array<int, int>
     */
    private function deleteUnusedPatientFiles(PatientAccount $account): array
    {
        $linkedFromClinic = PatientLinkRequest::where('patient_account_id', $account->id)
            ->where('status', PatientLinkRequest::APPROVED)
            ->pluck('patient_id');

        return Patient::withTrashed()
            ->where('patient_account_id', $account->id)
            ->whereNull('created_by_user_id')
            ->whereKeyNot($linkedFromClinic)
            ->whereDoesntHave('visits', fn ($query) => $query->withTrashed())
            ->whereDoesntHave('medicalRecords', fn ($query) => $query->withTrashed())
            ->lockForUpdate()
            ->get()
            ->each(fn (Patient $patient) => $patient->forceDelete())
            ->modelKeys();
    }

    private function deleteStoredFile(MedicalRecord $record): void
    {
        try {
            Storage::disk($record->disk ?: 'private')->delete($record->file_path);
        } catch (Throwable $exception) {
            // الحساب حُذف فعلاً، فلا نعيد خطأ للمريض. المسار في السجل ليُحذف الملف يدوياً
            Log::critical('[Clinic Account] تعذّر حذف ملف مستند بعد حذف الحساب.', [
                'record_id' => $record->id,
                'file_path' => $record->file_path,
                'error'     => $exception->getMessage(),
            ]);
        }
    }
}
