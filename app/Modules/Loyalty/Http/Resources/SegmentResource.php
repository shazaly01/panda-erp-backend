<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\Segment
 */
class SegmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'color'         => $this->color,
            'sort_order'    => (int) $this->sort_order,
            'is_active'     => (bool) ($this->is_active ?? true),
            'notes'         => $this->notes,
            'members_count' => $this->whenCounted('members'),
        ];
    }
}
