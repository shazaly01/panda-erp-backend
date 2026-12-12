<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PosTableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $activeOrder = $this->relationLoaded('activeOrder') ? $this->activeOrder : null;

        return [
            'id' => $this->id,
            'pos_terminal_id' => $this->pos_terminal_id,
            'name' => $this->name,
            'code' => $this->code,
            'section' => $this->section,
            'capacity' => (int) $this->capacity,
            'sort_order' => (int) $this->sort_order,
            'is_active' => (bool) $this->is_active,
            'is_occupied' => $this->when(
                $this->relationLoaded('activeOrder'),
                fn (): bool => $activeOrder !== null
            ),
            'active_order' => $this->whenLoaded('activeOrder', function () use ($activeOrder): ?array {
                if (! $activeOrder) {
                    return null;
                }

                $openedAt = $activeOrder->created_at ?? $activeOrder->invoice_date;
                $elapsedMinutes = $openedAt
                    ? max(0, (int) Carbon::parse($openedAt)->diffInMinutes(Carbon::now()))
                    : 0;

                $itemsCount = $activeOrder->items_count !== null
                    ? (int) $activeOrder->items_count
                    : ($activeOrder->relationLoaded('items') ? $activeOrder->items->count() : 0);

                $totalQuantity = $activeOrder->items_sum_quantity !== null
                    ? round((float) $activeOrder->items_sum_quantity, 4)
                    : ($activeOrder->relationLoaded('items')
                        ? round((float) $activeOrder->items->sum('quantity'), 4)
                        : 0.0);

                $customerName = $activeOrder->customer_name_text
                    ?: ($activeOrder->relationLoaded('partner') ? $activeOrder->partner?->name : null);

                $cashierName = $activeOrder->relationLoaded('creator')
                    ? ($activeOrder->creator?->full_name ?: $activeOrder->creator?->username)
                    : null;

                return [
                    'id' => $activeOrder->id,
                    'invoice_number' => $activeOrder->invoice_number,
                    'shift_id' => $activeOrder->shift_id,
                    'order_type' => $activeOrder->order_type,
                    'table_label' => $activeOrder->table_label ?: $this->name,
                    'total_amount' => (float) $activeOrder->total_amount,
                    'items_count' => $itemsCount,
                    'total_quantity' => $totalQuantity,
                    'opened_at' => $openedAt?->toIso8601String(),
                    'elapsed_minutes' => $elapsedMinutes,
                    'customer_name' => $customerName,
                    'cashier_name' => $cashierName,
                    'notes' => $activeOrder->notes,
                ];
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
