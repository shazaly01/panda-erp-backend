<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\Level
 */
class LevelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'color'         => $this->color,
            'threshold'     => (float) $this->threshold,
            'multiplier'    => (float) $this->multiplier,
            'is_active'     => (bool) ($this->is_active ?? true),
            'members_count' => $this->whenCounted('members'),
        ];
    }
}
