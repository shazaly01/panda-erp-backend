<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MedicalRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                        => $this->id,
            'patient_id'                => $this->patient_id,
            'visit_id'                  => $this->visit_id,
            'medical_center_id'         => $this->medical_center_id,
            'doctor_id'                 => $this->doctor_id,
            'category'                  => $this->category?->value,
            'category_label'            => $this->category?->label(),
            'title'                     => $this->title,
            'record_date'               => $this->record_date?->toDateString(),
            'mime_type'                 => $this->mime_type,
            'file_size'                 => $this->file_size !== null ? (int) $this->file_size : null,
            'is_pdf'                    => $this->mime_type === 'application/pdf',
            'is_image'                  => str_starts_with((string) $this->mime_type, 'image/'),
            'uploader_role'             => $this->uploader_role?->value,
            'uploader_role_label'       => $this->uploader_role?->label(),
            'uploaded_by_user_id'       => $this->uploaded_by_user_id,
            'uploaded_by_account_id'    => $this->uploaded_by_account_id,
            'verification_status'       => $this->verification_status?->value,
            'verification_status_label' => $this->verification_status?->label(),
            'verified_by_user_id'       => $this->verified_by_user_id,
            'verified_by_name'          => $this->whenLoaded('verifiedByUser', fn (): ?string => $this->verifiedByUser?->full_name),
            'verified_at'               => $this->verified_at?->toDateTimeString(),
            'quick_notes'               => $this->quick_notes,
            'patient'                   => new PatientResource($this->whenLoaded('patient')),
            'visit'                     => new VisitResource($this->whenLoaded('visit')),
            'medical_center'            => new MedicalCenterResource($this->whenLoaded('medicalCenter')),
            'doctor'                    => new DoctorResource($this->whenLoaded('doctor')),
            'created_at'                => $this->created_at?->toDateTimeString(),
            'updated_at'                => $this->updated_at?->toDateTimeString(),
        ];
    }
}