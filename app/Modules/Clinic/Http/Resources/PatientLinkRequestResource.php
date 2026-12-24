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
            ]),
            'patient'          => new PatientResource($this->whenLoaded('patient')),
            'reviewed_by_name' => $this->whenLoaded('reviewedBy', fn (): ?string => $this->reviewedBy?->full_name),
            'reviewed_at'      => $this->reviewed_at?->toDateTimeString(),
            'created_at'       => $this->created_at?->toDateTimeString(),
        ];
    }
}
