<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PosTerminalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'branch_id' => $this->branch_id,
            'warehouse_id' => $this->warehouse_id,
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ] : null),
            'bom_warehouse_id' => $this->bom_warehouse_id,
            'bom_warehouse' => $this->whenLoaded('bomWarehouse', fn () => $this->bomWarehouse ? [
                'id' => $this->bomWarehouse->id,
                'name' => $this->bomWarehouse->name,
            ] : null),
            'effective_bom_warehouse_id' => $this->getEffectiveBomWarehouseId(),
            'cost_center_id' => $this->cost_center_id,
            'cost_center' => $this->whenLoaded('costCenter', fn () => $this->costCenter ? [
                'id' => $this->costCenter->id,
                'code' => $this->costCenter->code,
                'name' => $this->costCenter->name,
            ] : null),
            'price_list_id' => $this->price_list_id,
            'price_list' => $this->whenLoaded('priceList', fn () => $this->priceList ? [
                'id' => $this->priceList->id,
                'name' => $this->priceList->name,
            ] : null),
            'box_id' => $this->box_id,
            'box' => $this->whenLoaded('box', fn () => $this->box ? [
                'id' => $this->box->id,
                'name' => $this->box->name,
            ] : null),
            'bank_account_id' => $this->bank_account_id,
            'bank_account' => $this->whenLoaded('bankAccount', fn () => $this->bankAccount ? [
                'id' => $this->bankAccount->id,
                'bank_name' => $this->bankAccount->bank_name,
                'account_name' => $this->bankAccount->account_name,
                'account_number' => $this->bankAccount->account_number,
            ] : null),
            'default_partner_id' => $this->default_partner_id,
            'default_partner' => $this->whenLoaded('defaultPartner', fn () => $this->defaultPartner ? [
                'id' => $this->defaultPartner->id,
                'name' => $this->defaultPartner->name,
                'phone' => $this->defaultPartner->phone,
            ] : null),
            'ui_mode' => $this->ui_mode,
            'allowed_category_ids' => $this->getNormalizedAllowedCategoryIds(),
            'allowed_user_ids' => is_array($this->allowed_user_ids)
                ? array_values(array_map('intval', $this->allowed_user_ids))
                : null,
            'settings' => $this->settings,
            'effective_settings' => $this->getEffectiveSettings(),
            'is_active' => (bool) $this->is_active,
            'is_occupied' => $this->when(
                $this->relationLoaded('openShifts') || $this->relationLoaded('openShift'),
                fn () => $this->relationLoaded('openShifts')
                    ? $this->openShifts->isNotEmpty()
                    : $this->openShift !== null
            ),
            'open_shifts_count' => $this->when(
                $this->relationLoaded('openShifts') || $this->open_shifts_count !== null,
                fn () => $this->relationLoaded('openShifts')
                    ? $this->openShifts->count()
                    : (int) $this->open_shifts_count
            ),
            'open_shifts' => $this->whenLoaded('openShifts', fn () => $this->openShifts->map(
                static fn ($shift): array => [
                    'id' => $shift->id,
                    'shift_number' => $shift->shift_number,
                    'user_id' => $shift->user_id,
                    'user_name' => $shift->user?->full_name ?? $shift->user?->name ?? $shift->user?->username,
                    'opened_at' => $shift->opened_at?->toIso8601String(),
                ]
            )->values()->all()),
            'open_shift' => $this->whenLoaded('openShift', fn () => $this->openShift ? [
                'id' => $this->openShift->id,
                'shift_number' => $this->openShift->shift_number,
                'user_id' => $this->openShift->user_id,
                'user_name' => $this->openShift->user?->full_name ?? $this->openShift->user?->name ?? $this->openShift->user?->username,
                'opened_at' => $this->openShift->opened_at?->toIso8601String(),
            ] : null),
            'shifts_count' => $this->whenCounted('shifts'),
            'tables_count' => $this->whenCounted('tables'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}