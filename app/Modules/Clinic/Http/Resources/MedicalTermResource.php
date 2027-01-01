<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MedicalTermResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'specialty_id'       => $this->specialty_id,
            'specialty_field_id' => $this->specialty_field_id,
            'category'           => $this->category->value,
            'name'               => $this->name,
            'keywords'           => $this->keywords,
            'has_side'           => $this->has_side,
            'usage_count'        => $this->usage_count,
        ];
    }
}
