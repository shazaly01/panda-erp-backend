<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MedicalCenterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'code'              => $this->code,
            'name'              => $this->name,
            'english_name'      => $this->english_name,
            'type'              => $this->type,
            'phone'             => $this->phone,
            'email'             => $this->email,
            'city'              => $this->city,
            'address'           => $this->address,
            'logo_path'         => $this->logo_path,
            'latitude'          => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude'         => $this->longitude !== null ? (float) $this->longitude : null,
            'is_active'         => (bool) $this->is_active,
            'notes'             => $this->when(! $request->user() instanceof PatientAccount, $this->notes),
            'doctor_assignment' => $this->whenPivotLoaded('clinic_center_doctor', fn (): array => [
                'room_number'          => $this->pivot->room_number,
                'consultation_minutes' => $this->pivot->consultation_minutes !== null ? (int) $this->pivot->consultation_minutes : null,
                'max_daily_bookings'   => $this->pivot->max_daily_bookings !== null ? (int) $this->pivot->max_daily_bookings : null,
                'is_active'            => (bool) $this->pivot->is_active,
            ]),
            'doctors'           => DoctorResource::collection($this->whenLoaded('doctors')),
            'schedules'         => DoctorScheduleResource::collection($this->whenLoaded('schedules')),
            'staff'             => $this->whenLoaded('staff', fn () => $this->staff->map(fn (object $member): array => [
                'assignment_id' => (int) $member->assignment_id,
                'user_id'       => (int) $member->user_id,
                'full_name'     => $member->full_name,
                'username'      => $member->username,
                'phone'         => $member->phone,
                'email'         => $member->email,
                'user_status'   => $member->user_status,
                'staff_role'    => $member->staff_role,
                'is_active'     => (bool) $member->is_active,
            ])->values()),
            'created_at'        => $this->created_at?->toDateTimeString(),
            'updated_at'        => $this->updated_at?->toDateTimeString(),
        ];
    }
}