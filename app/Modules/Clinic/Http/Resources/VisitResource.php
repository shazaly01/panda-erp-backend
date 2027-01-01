<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\VisitAnswer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VisitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isPatient = $request->user() instanceof PatientAccount;

        return [
            'id'                      => $this->id,
            'visit_code'              => $this->visit_code,
            'medical_center_id'       => $this->medical_center_id,
            'clinic_shift_id'         => $this->clinic_shift_id,
            'doctor_id'               => $this->doctor_id,
            'patient_id'              => $this->patient_id,
            'booked_by_account_id'    => $this->booked_by_account_id,
            'booked_by_user_id'       => $this->when(! $isPatient, $this->booked_by_user_id),
            'visit_date'              => $this->visit_date?->toDateString(),
            'booking_source'          => $this->booking_source?->value,
            'booking_source_label'    => $this->booking_source?->label(),
            'queue_number'            => $this->queue_number,
            'sort_order'              => $this->when(! $isPatient, fn (): float => (float) $this->sort_order),
            'status'                  => $this->status?->value,
            'status_label'            => $this->status?->label(),
            'is_in_active_queue'      => $this->status?->isInActiveQueue() ?? false,
            'is_terminal'             => $this->status?->isTerminal() ?? false,
            'is_confirmed_by_patient' => (bool) $this->is_confirmed_by_patient,
            'confirmed_at'            => $this->confirmed_at?->toDateTimeString(),
            'check_in_at'             => $this->check_in_at?->toDateTimeString(),
            'entered_at'              => $this->entered_at?->toDateTimeString(),
            'exited_at'               => $this->exited_at?->toDateTimeString(),
            'chief_complaint'         => $this->chief_complaint,
            // الطبيب يحفظ أثناء الكشف، ولا يصل المريض إلا ما انتهى إليه
            'diagnosis'               => $isPatient && $this->status !== VisitStatus::COMPLETED ? null : $this->diagnosis,
            'doctor_notes'            => $this->when(! $isPatient, $this->doctor_notes),
            'follow_up_date'          => $this->follow_up_date?->toDateString(),
            'cancelled_reason'        => $this->cancelled_reason,
            // الحساب قد يكون مشتركاً بين الأسرة، فلا يرى التطبيق إجابات الكرت
            'answers'                 => $this->when(
                ! $isPatient && $this->resource->relationLoaded('answers'),
                fn () => VisitAnswerResource::collection(
                    $this->answers->each(fn (VisitAnswer $answer) => $answer->setRelation('visit', $this->resource))
                        ->sortBy([['field.sort_order', 'asc'], ['specialty_field_id', 'asc']])->values()
                )
            ),
            'medical_records_count'   => $this->whenCounted('medicalRecords'),
            'has_pending_link'        => $this->whenHas('has_pending_link', fn ($value): bool => (bool) $value),
            'medical_center'          => new MedicalCenterResource($this->whenLoaded('medicalCenter')),
            'shift'                   => new ClinicShiftResource($this->whenLoaded('shift')),
            'doctor'                  => new DoctorResource($this->whenLoaded('doctor')),
            'patient'                 => new PatientResource($this->whenLoaded('patient')),
            'medical_records'         => MedicalRecordResource::collection($this->whenLoaded('medicalRecords')),
            'created_at'              => $this->created_at?->toDateTimeString(),
            'updated_at'              => $this->updated_at?->toDateTimeString(),
        ];
    }
}