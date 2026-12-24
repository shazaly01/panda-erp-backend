<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClinicShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'medical_center_id'    => $this->medical_center_id,
            'doctor_id'            => $this->doctor_id,
            'schedule_id'          => $this->schedule_id,
            'shift_date'           => $this->shift_date?->toDateString(),
            'shift_label'          => $this->shift_label,
            'scheduled_start_time' => $this->scheduled_start_time,
            'scheduled_end_time'   => $this->scheduled_end_time,
            'status'               => $this->status?->value,
            'status_label'         => $this->status?->label(),
            'is_accepting_queue'   => $this->status?->isAcceptingQueue() ?? false,
            'actual_start_time'    => $this->actual_start_time?->toDateTimeString(),
            'actual_end_time'      => $this->actual_end_time?->toDateTimeString(),
            'opened_by_user_id'    => $this->opened_by_user_id,
            'closed_by_user_id'    => $this->closed_by_user_id,
            'notes'                => $this->when(! $request->user() instanceof PatientAccount, $this->notes),
            'visits_count'         => $this->whenCounted('visits'),
            'medical_center'       => new MedicalCenterResource($this->whenLoaded('medicalCenter')),
            'doctor'               => new DoctorResource($this->whenLoaded('doctor')),
            'schedule'             => new DoctorScheduleResource($this->whenLoaded('schedule')),
            'visits'               => VisitResource::collection($this->whenLoaded('visits')),
            'created_at'           => $this->created_at?->toDateTimeString(),
            'updated_at'           => $this->updated_at?->toDateTimeString(),
        ];
    }
}