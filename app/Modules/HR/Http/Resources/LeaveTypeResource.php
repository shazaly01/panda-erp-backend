<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'is_paid'           => (bool) $this->is_paid,
            'max_days_per_year' => $this->is_paid ? (float) $this->max_days_per_year : null,
            'requests_count'    => $this->whenCounted('requests'),
        ];
    }
}
