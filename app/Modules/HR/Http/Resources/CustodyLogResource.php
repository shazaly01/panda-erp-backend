<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use App\Http\Resources\Api\DocumentResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustodyLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'custody_id' => $this->custody_id,
            'custody' => $this->whenLoaded('custody', fn () => $this->custody ? [
                'id' => $this->custody->id,
                'code' => $this->custody->code,
                'item_name' => $this->custody->item_name,
                'reference_number' => $this->custody->reference_number,
                'estimated_value' => (float) $this->custody->estimated_value,
            ] : null),
            'action' => $this->action?->value,
            'action_label' => $this->action?->label(),
            'quantity' => $this->quantity,
            'action_date' =>$this->action_date?->toDateString(),
            'condition' => $this->condition?->value,
            'condition_label' => $this->condition?->label(),
            'notes' => $this->notes,
            'from_employee_id' => $this->from_employee_id,
            'from_employee' => $this->whenLoaded('fromEmployee', fn () => $this->fromEmployee ? [
                'id' => $this->fromEmployee->id,
                'full_name' => $this->fromEmployee->full_name,
                'employee_number' => $this->fromEmployee->employee_number,
            ] : null),
            'to_employee_id' => $this->to_employee_id,
            'to_employee' => $this->whenLoaded('toEmployee', fn () => $this->toEmployee ? [
                'id' => $this->toEmployee->id,
                'full_name' => $this->toEmployee->full_name,
                'employee_number' => $this->toEmployee->employee_number,
            ] : null),
            'warehouse_id' => $this->warehouse_id,
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ] : null),
            'performed_by' => $this->performed_by,
            'performer' => $this->whenLoaded('performer', fn () => $this->performer ? [
                'id' => $this->performer->id,
                'name' => $this->performer->full_name,
            ] : null),
            'documents' => DocumentResource::collection($this->whenLoaded('documents')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
