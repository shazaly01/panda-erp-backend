<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierTermsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                    => $this->id,
            'supplier_id'           => $this->supplier_id,
            'supplier_name'         => $this->whenLoaded('supplier', fn () => $this->supplier->name),
            'supplier_phone'        => $this->whenLoaded('supplier', fn () => $this->supplier->phone),
            'commission_type'       => $this->commission_type->value,
            'commission_type_label' => $this->commission_type->label(),
            'commission_value'      => (float) $this->commission_value,
            'covers_repeat_orders'  => (bool) $this->covers_repeat_orders,
            'notes'                 => $this->notes,
        ];
    }
}
