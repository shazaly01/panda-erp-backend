<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientLinkRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'status'           => $this->status,
            'account'          => $this->whenLoaded('account', fn (): array => [
                'id'        => $this->account->id,
                'full_name' => $this->account->full_name,
                'phone'     => $this->account->phone,
                // ملف صاحب الحساب للمقارنة مع الملف القديم
                'profile'   => $this->account->relationLoaded('selfProfile') && $this->account->selfProfile ? [
                    'gender'       => $this->account->selfProfile->gender?->value,
                    'gender_label' => $this->account->selfProfile->gender?->label(),
                    'birth_date'   => $this->account->selfProfile->birth_date?->toDateString(),
                    'age'          => $this->account->selfProfile->age(),
                    'is_from_app'  => $this->account->selfProfile->created_by_user_id === null,
                ] : null,
            ]),
            'patient'          => new PatientResource($this->whenLoaded('patient')),
            'reviewed_by_name' => $this->whenLoaded('reviewedBy', fn (): ?string => $this->reviewedBy?->full_name),
            'reviewed_at'      => $this->reviewed_at?->toDateTimeString(),
            'created_at'       => $this->created_at?->toDateTimeString(),
        ];
    }
}
