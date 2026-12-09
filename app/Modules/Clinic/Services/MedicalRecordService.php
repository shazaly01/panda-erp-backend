<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\RecordUploaderRole;
use App\Modules\Clinic\Enums\VerificationStatus;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MedicalRecordService
{
    public function store(array $data, UploadedFile $file, User|PatientAccount $actor): MedicalRecord
    {
        $patientId = (int) $data['patient_id'];
        $visit = ! empty($data['visit_id']) ? Visit::find((int) $data['visit_id']) : null;

        if ($visit && (int) $visit->patient_id !== $patientId) {
            throw ValidationException::withMessages([
                'visit_id' => ['الزيارة المحددة لا تتبع لملف المريض المختار.'],
            ]);
        }

        $resolvedCenterId = isset($data['medical_center_id']) && $data['medical_center_id'] !== null
            ? (int) $data['medical_center_id']
            : ($visit?->medical_center_id !== null ? (int) $visit->medical_center_id : null);

        if ($actor instanceof User && ! ClinicCenterScope::canAccessCenter($actor, $resolvedCenterId, true)) {
            throw new AuthorizationException('ليس لديك صلاحية أرشفة مستندات طبية لهذا المركز الصحي.');
        }

        $disk = 'private';
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $directory = sprintf('clinic/patients/%d/%s', $patientId, now()->format('Y/m'));
        $fileName = Str::uuid()->toString() . '.' . $extension;

        $storedPath = Storage::disk($disk)->putFileAs($directory, $file, $fileName);

        if (! is_string($storedPath) || $storedPath === '') {
            throw new RuntimeException('تعذّر حفظ الملف الطبي على وحدة التخزين.');
        }

        try {
            return DB::transaction(function () use ($data, $file, $actor, $disk, $storedPath, $patientId, $visit, $resolvedCenterId): MedicalRecord {
                $uploaderMeta = $this->resolveUploaderMetadata($actor);

                $record = MedicalRecord::create([
                    'patient_id'             => $patientId,
                    'visit_id'               => $visit?->id,
                    'medical_center_id'      => $resolvedCenterId,
                    'doctor_id'              => $data['doctor_id'] ?? $visit?->doctor_id,
                    'category'               => $data['category'],
                    'title'                  => $data['title'] ?? null,
                    'record_date'            => $data['record_date'],
                    'file_path'              => $storedPath,
                    'disk'                   => $disk,
                    'mime_type'              => $file->getClientMimeType(),
                    'file_size'              => $file->getSize(),
                    'uploader_role'          => $uploaderMeta['uploader_role'],
                    'uploaded_by_user_id'    => $uploaderMeta['uploaded_by_user_id'],
                    'uploaded_by_account_id' => $uploaderMeta['uploaded_by_account_id'],
                    'verification_status'    => $uploaderMeta['verification_status'],
                    'verified_by_user_id'    => $uploaderMeta['verified_by_user_id'],
                    'verified_at'            => $uploaderMeta['verified_at'],
                    'quick_notes'            => $data['quick_notes'] ?? null,
                ]);

                return $record->load(['patient', 'visit', 'medicalCenter', 'doctor.user']);
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($storedPath);
            throw $exception;
        }
    }

    public function verify(MedicalRecord $record, array $data, User $verifier): MedicalRecord
    {
        $record->update([
            'verification_status' => $data['verification_status'],
            'verified_by_user_id' => $verifier->id,
            'verified_at'         => now(),
            'quick_notes'         => array_key_exists('quick_notes', $data) ? $data['quick_notes'] : $record->quick_notes,
        ]);

        return $record->fresh(['patient', 'visit', 'medicalCenter', 'doctor.user', 'verifiedByUser']);
    }

    public function streamFile(MedicalRecord $record, bool $download = false): StreamedResponse
    {
        $disk = $record->disk ?: 'private';
        $filesystem = Storage::disk($disk);

        if (! $filesystem instanceof FilesystemAdapter) {
            throw new RuntimeException("قرص التخزين [{$disk}] لا يدعم بث الملفات.");
        }

        abort_unless(
            $filesystem->exists($record->file_path),
            404,
            'الملف الطبي غير موجود على وحدة التخزين.'
        );

        $extension = pathinfo($record->file_path, PATHINFO_EXTENSION);
        $sluggedTitle = $record->title ? Str::slug($record->title) : '';
        $baseName = $sluggedTitle !== '' ? $sluggedTitle : ('medical-record-' . $record->id);
        $downloadName = $extension !== '' ? "{$baseName}.{$extension}" : $baseName;
        $mimeType = $record->mime_type ?: 'application/octet-stream';

        if ($download) {
            return $filesystem->download($record->file_path, $downloadName, [
                'Content-Type' => $mimeType,
            ]);
        }

        return $filesystem->response($record->file_path, $downloadName, [
            'Content-Type' => $mimeType,
        ], 'inline');
    }

    public function delete(MedicalRecord $record): void
    {
        $record->delete();
    }

    protected function resolveUploaderMetadata(User|PatientAccount $actor): array
    {
        if ($actor instanceof PatientAccount) {
            return [
                'uploader_role'          => RecordUploaderRole::PATIENT,
                'uploaded_by_user_id'    => null,
                'uploaded_by_account_id' => $actor->id,
                'verification_status'    => VerificationStatus::PENDING,
                'verified_by_user_id'    => null,
                'verified_at'            => null,
            ];
        }

        $uploaderRole = match (true) {
            $actor->hasRole('Doctor')   => RecordUploaderRole::DOCTOR,
            $actor->hasRole('Lab Tech') => RecordUploaderRole::LAB,
            default                     => RecordUploaderRole::RECEPTION,
        };

        return [
            'uploader_role'          => $uploaderRole,
            'uploaded_by_user_id'    => $actor->id,
            'uploaded_by_account_id' => null,
            'verification_status'    => VerificationStatus::APPROVED,
            'verified_by_user_id'    => $actor->id,
            'verified_at'            => now(),
        ];
    }
}