<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Resources;

use App\Modules\Kitchen\Models\KitchenSectionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class KitchenSectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'name'               => $this->name,
            'cost_center_id'     => $this->cost_center_id,
            'cost_center'        => $this->whenLoaded('costCenter', fn () => ['id' => $this->costCenter->id, 'name' => $this->costCenter->name]),
            'expense_account_id' => $this->expense_account_id,
            'expense_account'    => $this->whenLoaded('expenseAccount', fn () => [
                'id' => $this->expenseAccount->id, 'code' => $this->expenseAccount->code, 'name' => $this->expenseAccount->name,
            ]),
            'tolerance_percent'  => (float) $this->tolerance_percent,
            'show_expected'      => $this->show_expected,
            'is_active'          => $this->is_active,
            'notes'              => $this->notes,
            'open_shift'         => $this->whenLoaded('openShift', fn () => $this->openShift ? new KitchenShiftResource($this->openShift) : null),
            'sell_categories'    => $this->whenLoaded('items', fn () => $this->items
                ->where('role', KitchenSectionItem::ROLE_SELL)->whereNotNull('category_id')
                ->map(fn ($item): array => ['id' => $item->category_id, 'name' => $item->category?->name])->values()),
            'sell_products'      => $this->whenLoaded('items', fn () => $this->items
                ->where('role', KitchenSectionItem::ROLE_SELL)->whereNotNull('product_id')
                ->map(fn ($item): array => ['id' => $item->product_id, 'name' => $item->product?->name])->values()),
            'count_items'        => $this->whenLoaded('items', fn () => $this->items
                ->where('role', KitchenSectionItem::ROLE_COUNT)
                ->map(fn ($item): array => [
                    'product_id'      => $item->product_id,
                    'product_name'    => $item->product?->name,
                    'product_unit_id' => $item->product_unit_id,
                    'units'           => $item->product?->units->map(fn ($unit): array => ['id' => $unit->id, 'name' => $unit->unit?->name])->values() ?? [],
                ])->values()),
        ];
    }
}
