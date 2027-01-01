<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** بيانات عامة يراها الزائر: لا تشمل هاتف الطبيب أو بريده أو رقم ترخيصه. */
class CatalogDoctorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'full_name'       => $this->user?->full_name,
            'title'           => $this->title,
            'bio'             => $this->bio,
            'avatar_path'     => $this->avatar_path,
            'photo_path'      => $this->photoPath(),
            'specialty'       => new CatalogSpecialtyResource($this->whenLoaded('specialty')),
            'medical_centers' => CatalogCenterResource::collection($this->whenLoaded('medicalCenters')),
            'next_available'  => $this->resource->getAttribute('next_available'),
        ];
    }
}
