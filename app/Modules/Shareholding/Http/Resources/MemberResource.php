<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'member_number'   => $this->member_number,
            'type'            => $this->type,
            'name'            => $this->name,
            'national_id'     => $this->national_id,
            'phone'           => $this->phone,
            'email'           => $this->email,
            'address'         => $this->address,
            'is_founder'      => (bool) $this->is_founder,
            'status'          => $this->status->value,
            'status_label'    => $this->status->label(),
            'joined_at'       => $this->joined_at?->toDateString(),
            'left_at'         => $this->left_at?->toDateString(),
            'acceptance_ref'  => $this->acceptance_ref,
            'acceptance_date' => $this->acceptance_date?->toDateString(),
            'employee_id'     => $this->employee_id,
            'employee_name'   => $this->whenLoaded('employee', fn () => $this->employee?->full_name),
            'partner_id'      => $this->partner_id,
            'partner_name'    => $this->whenLoaded('partner', fn () => $this->partner?->name),
            'notes'           => $this->notes,
            'shares_balance'  => $this->when($this->hasAttribute('shares_balance'), fn () => (int) $this->shares_balance),
            'subscriptions'   => ShareSubscriptionResource::collection($this->whenLoaded('subscriptions')),
            'movements'       => ShareMovementResource::collection($this->whenLoaded('movements')),
            'certificates'    => ShareCertificateResource::collection($this->whenLoaded('certificates')),
            'requests'        => MemberRequestResource::collection($this->whenLoaded('requests')),
            'created_at'      => $this->created_at?->toDateTimeString(),
            'updated_at'      => $this->updated_at?->toDateTimeString(),
        ];
    }
}
