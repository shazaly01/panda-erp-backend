<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** بيانات عامة يراها الزائر: لا تشمل البريد أو الملاحظات الداخلية. */
class CatalogCenterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'type'        => $this->type,
            'phone'       => $this->phone,
            'city'        => $this->city,
            'address'     => $this->address,
            'logo_path'   => $this->logo_path,
            'latitude'    => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude'   => $this->longitude !== null ? (float) $this->longitude : null,
            'room_number' => $this->whenPivotLoaded('clinic_center_doctor', fn (): ?string => $this->pivot->room_number),
        ];
    }
}
