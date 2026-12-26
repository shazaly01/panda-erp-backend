<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use App\Modules\Shareholding\Models\ShareCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShareCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'number'        => $this->number,
            'member_id'     => $this->member_id,
            'member_name'   => $this->whenLoaded('member', fn () => $this->member->name),
            'member_number' => $this->whenLoaded('member', fn () => $this->member->member_number),
            'national_id'   => $this->whenLoaded('member', fn () => $this->member->national_id),
            'serial_from'   => $this->serial_from,
            'serial_to'     => $this->serial_to,
            'shares_count'  => $this->shares_count,
            'unit_value'    => (float) $this->unit_value,
            'total_value'   => round($this->shares_count * (float) $this->unit_value, 2),
            'issued_at'     => $this->issued_at->toDateString(),
            'status'        => $this->status,
            'status_label'  => $this->status === ShareCertificate::ACTIVE ? 'سارية' : 'ملغاة',
            'cancelled_at'  => $this->cancelled_at?->toDateString(),
            'cancel_reason' => $this->cancel_reason,
        ];
    }
}
