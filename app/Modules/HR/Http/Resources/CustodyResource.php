<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use App\Http\Resources\Api\DocumentResource;
use App\Modules\HR\Enums\CustodyStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustodyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // العهدة التي كلها في مكان واحد تظهر حالتها وموظفها مباشرة، والموزعة تُقرأ من holdings
        $holdings = $this->holdings;
        $only = $holdings->count() === 1 ? $holdings->first() : null;
        $statuses = $holdings->pluck('status')->unique();
        $status = $statuses->count() === 1 ? $statuses->first() : null;
        $quantityIn = fn (CustodyStatus $wanted): int => (int) $holdings->where('status', $wanted)->sum('quantity');

        return [
            'id' => $this->id,
            'code' => $this->code,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'code' => $this->category->code,
            ] : null),
            'quantity' => $this->quantity,
            'quantities' => [
                'available' => $quantityIn(CustodyStatus::Available),
                'assigned' => $quantityIn(CustodyStatus::Assigned),
                'in_maintenance' => $quantityIn(CustodyStatus::InMaintenance),
                'damaged' => $quantityIn(CustodyStatus::Damaged),
                'lost' => $quantityIn(CustodyStatus::Lost),
                'retired' => $quantityIn(CustodyStatus::Retired),
                'returned_to_warehouse' => $quantityIn(CustodyStatus::ReturnedToWarehouse),
            ],
            'holdings' => CustodyHoldingResource::collection($holdings),
            'is_single_piece' => $this->isSinglePiece(),
            'employee_id' => $only?->employee_id,
            'employee' => $only !== null && $only->relationLoaded('employee')
                ? (new CustodyHoldingResource($only))->toArray($request)['employee']
                : null,
            'item_name' => $this->item_name,
            'brand' => $this->brand,
            'model' => $this->model,
            'reference_number' => $this->reference_number,
            'purchase_date' => $this->purchase_date?->toDateString(),
            'received_date' => $only?->received_date?->toDateString(),
            'return_date' => $only?->return_date?->toDateString(),
            'condition' => $only?->condition?->value,
            'condition_label' => $only?->condition?->label(),
            'status' => $status?->value ?? 'distributed',
            'status_label' => $status?->label() ?? 'موزّعة',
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
                'name' => $this->creator->full_name,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
