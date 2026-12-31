<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\PointMovement
 */
class PointMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'type'             => $this->type->value,
            'type_label'       => $this->type->label(),
            'points'           => (float) $this->points,
            'reason'           => $this->reason,
            'sales_invoice_id' => $this->sales_invoice_id,
            'invoice_number'   => $this->salesInvoice?->invoice_number,
            'happened_at'      => $this->happened_at?->toIso8601String(),
            'recorded_at'      => $this->created_at?->toIso8601String(),
            'created_by'       => $this->creator?->full_name ?? $this->creator?->username,
        ];
    }
}
