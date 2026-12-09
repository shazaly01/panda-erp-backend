<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'full_name'         => $this->full_name,
            'phone'             => $this->phone,
            'is_phone_verified' => $this->phone_verified_at !== null,
            'phone_verified_at' => $this->phone_verified_at?->toDateTimeString(),
            'status'            => $this->status,
            'last_login_at'     => $this->last_login_at?->toDateTimeString(),
            'self_profile'      => new PatientResource($this->whenLoaded('selfProfile')),
            'patients'          => PatientResource::collection($this->whenLoaded('patients')),
            'created_at'        => $this->created_at?->toDateTimeString(),
            'updated_at'        => $this->updated_at?->toDateTimeString(),
        ];
    }
}