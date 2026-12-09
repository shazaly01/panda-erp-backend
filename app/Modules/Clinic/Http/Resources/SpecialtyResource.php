<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SpecialtyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'code'          => $this->code,
            'name'          => $this->name,
            'english_name'  => $this->english_name,
            'description'   => $this->description,
            'icon'          => $this->icon,
            'sort_order'    => (int) $this->sort_order,
            'is_active'     => (bool) $this->is_active,
            'doctors_count' => $this->whenCounted('doctors'),
            'doctors'       => DoctorResource::collection($this->whenLoaded('doctors')),
            'created_at'    => $this->created_at?->toDateTimeString(),
            'updated_at'    => $this->updated_at?->toDateTimeString(),
        ];
    }
}