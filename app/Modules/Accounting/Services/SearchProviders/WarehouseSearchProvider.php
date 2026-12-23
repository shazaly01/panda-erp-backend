<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\SearchProviders;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Inventory\Models\Warehouse;

class WarehouseSearchProvider implements PartySearchProviderInterface
{
    public function getKey(): string
    {
        return 'warehouse';
    }

    public function getLabel(): string
    {
        return 'مستودع';
    }

    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array
    {
        // المستودعات ليست أطرافاً ذات رصيد مستقل في كشف الحساب، فلا تظهر في سياق كشوف الحساب
        if ($context === self::CONTEXT_STATEMENT) {
            return [];
        }

        $warehouses = Warehouse::query()
            ->with('account')
            ->where('is_active', true)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('code', 'like', "{$query}%")
                  ->orWhere('phone', 'like', "%{$query}%");
            })
            ->limit($limit)
            ->get();

        return $warehouses->map(function (Warehouse $warehouse) use ($query) {
            $accountDisplay = $warehouse->account
                ? "{$warehouse->account->code} - {$warehouse->account->name}"
                : 'حساب المخزون الافتراضي';

            return new PartySearchResult(
                key: "wh_{$warehouse->id}",
                code: (string) $warehouse->code,
                name: $warehouse->name,
                typeKey: $this->getKey(),
                typeLabel: $this->getLabel(),
                badgeColor: 'teal',
                accountId: $warehouse->account_id ? (int) $warehouse->account_id : null,
                partyType: Warehouse::class,
                partyId: (string) $warehouse->id,
                parentAccountName: $accountDisplay,
                disabled: !$warehouse->account_id,
                disabledReason: !$warehouse->account_id ? 'المستودع غير مربوط بحساب مالي' : null,
                phone: $warehouse->phone,
                score: PartySearchResult::matchScore($query, [$warehouse->code, $warehouse->phone], [$warehouse->name]) - 10,
            );
        })->all();
    }
}
