<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustodyHoldingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'custody_id' => $this->custody_id,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'condition' => $this->condition?->value,
            'condition_label' => $this->condition?->label(),
            'quantity' => $this->quantity,
            'employee_id' => $this->employee_id,
            'employee' => $this->whenLoaded('employee', fn () => $this->employee ? [
                'id' => $this->employee->id,
                'full_name' => $this->employee->full_name,
                'employee_number' => $this->employee->employee_number,
                'department' => $this->employee->relationLoaded('department') && $this->employee->department ? [
                    'id' => $this->employee->department->id,
                    'name' => $this->employee->department->name,
                ] : null,
                'position' => $this->employee->relationLoaded('position') && $this->employee->position ? [
                    'id' => $this->employee->position->id,
                    'title' => $this->employee->position->title ?? $this->employee->position->name ?? null,
                ] : null,
            ] : null),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ] : null),
            'received_date' => $this->received_date?->toDateString(),
            'return_date' => $this->return_date?->toDateString(),
            'custody' => $this->whenLoaded('custody', fn () => [
                'id' => $this->custody->id,
                'code' => $this->custody->code,
                'item_name' => $this->custody->item_name,
                'brand' => $this->custody->brand,
                'model' => $this->custody->model,
                'reference_number' => $this->custody->reference_number,
                'estimated_value' => (float) $this->custody->estimated_value,
                'warehouse_id' => $this->custody->warehouse_id,
                'warehouse_name' => $this->custody->relationLoaded('warehouse') ? $this->custody->warehouse?->name : null,
                'can_return_to_warehouse' => $this->custody->canReturnToWarehouse(),
                'category' => $this->custody->relationLoaded('category') && $this->custody->category ? [
                    'id' => $this->custody->category->id,
                    'name' => $this->custody->category->name,
                ] : null,
            ]),
        ];
    }
}
