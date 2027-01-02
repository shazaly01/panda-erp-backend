<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Resources;

use App\Modules\Core\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'phone'             => PhoneNumber::toLocal($this->phone, (string) config('studies.country_code')),
            'whatsapp_url'      => "https://wa.me/{$this->phone}",
            'study_id'          => $this->study_id,
            'study_name'        => $this->whenLoaded('study', fn () => $this->study->name),
            'size_name'         => $this->size_name,
            'region_id'         => $this->region_id,
            'region_name'       => $this->whenLoaded('region', fn () => $this->region->name),
            'materials'         => $this->materials,
            'status'            => $this->status->value,
            'status_label'      => $this->status->label(),
            'fulfilment'        => $this->fulfilment->value,
            'fulfilment_label'  => $this->fulfilment->label(),
            'supplier_id'       => $this->supplier_id,
            'supplier_name'     => $this->whenLoaded('supplier', fn () => $this->supplier?->name),
            'deal_amount'       => $this->deal_amount !== null ? (float) $this->deal_amount : null,
            'commission_amount' => $this->commission_amount !== null ? (float) $this->commission_amount : null,
            'staff_notes'       => $this->staff_notes,
            'created_at'        => $this->created_at?->toDateTimeString(),
        ];
    }
}
