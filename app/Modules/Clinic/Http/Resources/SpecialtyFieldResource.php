<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SpecialtyFieldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'specialty_id'  => $this->specialty_id,
            'label'         => $this->label,
            'english_label' => $this->english_label,
            'type'          => $this->type->value,
            'type_label'    => $this->type->label(),
            'filled_by'     => $this->filled_by->value,
            'sort_order'    => $this->sort_order,
            'terms'         => MedicalTermResource::collection($this->whenLoaded('terms')),
        ];
    }
}
