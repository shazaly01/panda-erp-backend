<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Resources;

use App\Modules\Loyalty\Services\LiabilityService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Loyalty\Models\LoyaltySettings
 */
class SettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'points_enabled'         => $this->points_enabled,
            'earn_amount'            => (float) $this->earn_amount,
            'earn_points'            => (float) $this->earn_points,
            'point_value'            => (float) $this->point_value,
            // كم يعود على العميل من كل 100 مشتريات، قبل مضاعف المستوى
            'return_percent'         => $this->returnPercent(),
            'earn_on_credit'         => $this->earn_on_credit,
            'daily_earning_invoices' => $this->daily_earning_invoices,
            'expiry_months'          => $this->expiry_months,
            'max_redeem_percent'     => (float) $this->max_redeem_percent,
            'min_redeem_points'      => (float) $this->min_redeem_points,
            'approval_mode'          => $this->approval_mode->value,
            'approval_above'         => $this->approval_above !== null ? (float) $this->approval_above : null,
            'level_basis'            => $this->level_basis->value,
            'level_period_months'    => $this->level_period_months,
            'transfer_min_days'      => $this->transfer_min_days,
            'cost_center_id'         => $this->cost_center_id,
            'cost_center_name'       => $this->costCenter?->name,
            'cost_center_required'   => app(LiabilityService::class)->needsCostCenter(),
            'updated_by'             => $this->updater?->full_name ?? $this->updater?->username,
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
