<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\Member
 */
class MemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'member_number'     => $this->member_number,
            'partner_id'        => $this->partner_id,
            'name'              => $this->partner?->name,
            'phone'             => $this->localPhone(),
            'is_active'         => $this->is_active,
            'segment_id'        => $this->segment_id,
            'segment'           => $this->segment !== null ? ['id' => $this->segment->id, 'name' => $this->segment->name, 'color' => $this->segment->color] : null,
            'level_id'          => $this->level_id,
            'level'             => $this->level !== null ? [
                'id'         => $this->level->id,
                'name'       => $this->level->name,
                'color'      => $this->level->color,
                'multiplier' => (float) $this->level->multiplier,
            ] : null,
            'is_potential'      => $this->isPotential(),
            'customer_status'   => $this->isPotential() ? 'عميل محتمل' : 'عميل فعلي',
            'joined_at'         => $this->joined_at?->toIso8601String(),
            'first_purchase_at' => $this->first_purchase_at?->toIso8601String(),
            'points_balance'    => $this->whenHas('movements_sum_points', fn ($sum): float => round((float) $sum, 4)),
        ];
    }
}
