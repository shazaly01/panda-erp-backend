<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class KitchenShiftResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'section_id' => $this->section_id,
            'section'    => $this->whenLoaded('section', fn () => ['id' => $this->section->id, 'name' => $this->section->name]),
            'cook_id'    => $this->cook_id,
            'cook'       => $this->whenLoaded('cook', fn () => ['id' => $this->cook->id, 'name' => $this->cook->name]),
            'opened_at'  => $this->opened_at->toIso8601String(),
            'closed_at'  => $this->closed_at?->toIso8601String(),
            'opened_by'  => $this->whenLoaded('opener', fn () => $this->opener?->name),
            'closed_by'  => $this->whenLoaded('closer', fn () => $this->closer?->name),
            'notes'      => $this->notes,
        ];
    }
}
