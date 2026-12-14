<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use App\Http\Resources\Api\DocumentResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustodyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'code' => $this->category->code,
            ] : null),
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
            'item_name' => $this->item_name,
            'brand' => $this->brand,
            'model' => $this->model,
            'reference_number' => $this->reference_number,
            'purchase_date' => $this->purchase_date?->toDateString(),
            'received_date' => $this->received_date?->toDateString(),
            'return_date' => $this->return_date?->toDateString(),
            'condition' => $this->condition?->value,
            'condition_label' => $this->condition?->label(),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'estimated_value' => (float) $this->estimated_value,
            'source_type' => $this->source_type?->value,
            'source_type_label' => $this->source_type?->label(),
            'can_return_to_warehouse' => $this->canReturnToWarehouse(),
            'purchase_issue_id' => $this->purchase_issue_id,
            'purchase_issue' => $this->whenLoaded('purchaseIssue', fn () => $this->purchaseIssue ? [
                'id' => $this->purchaseIssue->id,
                'issue_number' => $this->purchaseIssue->issue_number,
                'issue_date' => $this->purchaseIssue->issue_date?->toDateString(),
            ] : null),
            'warehouse_id' => $this->warehouse_id,
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ] : null),
            'product_id' => $this->product_id,
            'product' => $this->whenLoaded('product', fn () => $this->product ? [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'sku' => $this->product->sku ?? null,
            ] : null),
            'product_unit_id' => $this->product_unit_id,
            'stock_serial_id' => $this->stock_serial_id,
            'stock_serial' => $this->whenLoaded('stockSerial', fn () => $this->stockSerial ? [
                'id' => $this->stockSerial->id,
                'serial_number' => $this->stockSerial->serial_number,
                'status' => $this->stockSerial->status instanceof \BackedEnum
                    ? $this->stockSerial->status->value
                    : $this->stockSerial->status,
            ] : null),
            'notes' => $this->notes,
            'logs_count' => $this->whenCounted('logs'),
            'documents_count' => $this->whenCounted('documents'),
            'logs' => CustodyLogResource::collection($this->whenLoaded('logs')),
            'documents' => DocumentResource::collection($this->whenLoaded('documents')),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
