<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** بيانات عامة يراها الزائر قبل تسجيل الدخول. */
class CatalogSpecialtyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'   => $this->id,
            'name' => $this->name,
            'icon' => $this->icon,
        ];
    }
}
