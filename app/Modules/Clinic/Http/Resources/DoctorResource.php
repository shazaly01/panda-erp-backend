<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DoctorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isPatient = $request->user() instanceof PatientAccount;

        return [
            'id'                           => $this->id,
            'user_id'                      => $this->user_id,
            'full_name'                    => $this->whenLoaded('user', fn (): ?string => $this->user?->full_name),
            'phone'                        => $this->when(! $isPatient && $this->resource->relationLoaded('user'), fn (): ?string => $this->user?->phone),
            'email'                        => $this->when(! $isPatient && $this->resource->relationLoaded('user'), fn (): ?string => $this->user?->email),
            'specialty_id'                 => $this->specialty_id,
            'specialty'                    => new SpecialtyResource($this->whenLoaded('specialty')),
            'license_number'               => $this->license_number,
            'title'                        => $this->title,
            'bio'                          => $this->bio,
            'avatar_path'                  => $this->avatar_path,
            'photo_path'                   => $this->photoPath(),
            'default_consultation_minutes' => (int) $this->default_consultation_minutes,
            'return_consultation_minutes'  => (int) $this->return_consultation_minutes,
            'is_active'                    => (bool) $this->is_active,
            'center_assignment'            => $this->whenPivotLoaded('clinic_center_doctor', fn (): array => [
                'room_number'          => $this->pivot->room_number,
                'consultation_minutes' => $this->pivot->consultation_minutes !== null ? (int) $this->pivot->consultation_minutes : null,
                'max_daily_bookings'   => $this->pivot->max_daily_bookings !== null ? (int) $this->pivot->max_daily_bookings : null,
                'is_active'            => (bool) $this->pivot->is_active,
            ]),
            'medical_centers'              => MedicalCenterResource::collection($this->whenLoaded('medicalCenters')),
            'schedules'                    => DoctorScheduleResource::collection($this->whenLoaded('schedules')),
            'created_at'                   => $this->created_at?->toDateTimeString(),
            'updated_at'                   => $this->updated_at?->toDateTimeString(),
        ];
    }
}