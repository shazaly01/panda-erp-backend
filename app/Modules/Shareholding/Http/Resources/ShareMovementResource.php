<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShareMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'type'            => $this->type->value,
            'type_label'      => $this->type->label(),
            'shares'          => $this->shares,
            'unit_value'      => (float) $this->unit_value,
            'effective_date'  => $this->effective_date->toDateString(),
            'counts_from'     => $this->counts_from->toDateString(),
            'subscription_id' => $this->subscription_id,
            'request_id'      => $this->request_id,
            'voucher_id'      => $this->voucher_id,
        ];
    }
}
