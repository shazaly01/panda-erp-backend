<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * السعر كما سُجّل. حالته اليوم (تقديري أو قديم) تأتي من PriceBook
 */
class PriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'item_id'        => $this->item_id,
            'item_name'      => $this->whenLoaded('item', fn () => $this->item->name),
            'unit'           => $this->whenLoaded('item', fn () => $this->item->unit),
            'region_id'      => $this->region_id,
            'region_name'    => $this->whenLoaded('region', fn () => $this->region?->name ?? 'كل الولايات'),
            'type'           => $this->type->value,
            'type_label'     => $this->type->label(),
            'recorded_price' => (float) $this->price,
            'recorded_status' => $this->status->value,
            'price_date'     => $this->price_date->toDateString(),
            'supplier_id'    => $this->supplier_id,
            'supplier_name'  => $this->whenLoaded('supplier', fn () => $this->supplier?->name),
            'note'           => $this->note,
        ];
    }
}
