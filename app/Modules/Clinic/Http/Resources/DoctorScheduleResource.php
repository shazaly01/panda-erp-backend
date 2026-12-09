<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DoctorScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'medical_center_id' => $this->medical_center_id,
            'doctor_id'         => $this->doctor_id,
            'day_of_week'       => (int) $this->day_of_week,
            'day_name'          => $this->dayName(),
            'shift_label'       => $this->shift_label,
            'start_time'        => $this->start_time,
            'end_time'          => $this->end_time,
            'max_bookings'      => $this->max_bookings !== null ? (int) $this->max_bookings : null,
            'is_active'         => (bool) $this->is_active,
            'medical_center'    => new MedicalCenterResource($this->whenLoaded('medicalCenter')),
            'doctor'            => new DoctorResource($this->whenLoaded('doctor')),
            'created_at'        => $this->created_at?->toDateTimeString(),
            'updated_at'        => $this->updated_at?->toDateTimeString(),
        ];
    }
}