<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Models\OfferItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\Offer
 */
class OfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status();

        return [
            'id'                  => $this->id,
            'name'                => $this->name,
            'type'                => $this->type->value,
            'type_label'          => $this->type->label(),
            'status'              => $status->value,
            'status_label'        => $status->label(),
            'discount_type'       => $this->discount_type?->value,
            'discount_type_label' => $this->discount_type?->label(),
            'discount_value'      => $this->discount_value !== null ? (float) $this->discount_value : null,
            'audience'            => $this->audience->value,
            'audience_label'      => $this->audience->label(),
            'segments'            => $this->whenLoaded('segments', fn () => $this->segments->map(fn ($segment): array => [
                'id' => $segment->id, 'name' => $segment->name, 'color' => $segment->color,
            ])),
            'code'                => $this->code,
            'starts_at'           => $this->starts_at?->toIso8601String(),
            'ends_at'             => $this->ends_at?->toIso8601String(),
            'stopped_at'          => $this->stopped_at?->toIso8601String(),
            'max_per_invoice'     => $this->max_per_invoice,
            'max_per_member'      => $this->max_per_member,
            'max_uses'            => $this->max_uses,
            'notes'               => $this->notes,
            // المستخدم لا يتغير محتواه: تقفل الشاشة حقوله
            'uses_count'          => $this->whenCounted('uses'),
            'targets'             => $this->whenLoaded('items', fn () => $this->rows(OfferItemRole::Target)),
            'buy_items'           => $this->whenLoaded('items', fn () => $this->rows(OfferItemRole::Buy)),
            'gift'                => $this->whenLoaded('items', fn () => $this->rows(OfferItemRole::Gift)[0] ?? null),
            'created_at'          => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(OfferItemRole $role): array
    {
        return $this->itemsWithRole($role)->map(fn (OfferItem $item): array => [
            'product_id'      => $item->product_id,
            'category_id'     => $item->category_id,
            'product_unit_id' => $item->product_unit_id,
            'unit_name'       => $item->productUnit?->unit?->name,
            'title'           => $item->title(),
            'quantity'        => (float) $item->quantity,
        ])->all();
    }
}
