<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CookResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'section_id'  => $this->section_id,
            'section'     => $this->whenLoaded('section', fn () => $this->section ? ['id' => $this->section->id, 'name' => $this->section->name] : null),
            'employee_id' => $this->employee_id,
            'employee'    => $this->whenLoaded('employee', fn () => $this->employee ? ['id' => $this->employee->id, 'name' => $this->employee->full_name] : null),
            'is_active'   => $this->is_active,
            'working_in'  => $this->whenLoaded('openShift', fn () => $this->openShift?->section->name),
        ];
    }
}
