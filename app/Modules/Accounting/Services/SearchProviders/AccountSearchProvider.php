<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\SearchProviders;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Models\Account;

class AccountSearchProvider implements PartySearchProviderInterface
{
    public function getKey(): string
    {
        return 'account';
    }

    public function getLabel(): string
    {
        return 'حساب مالي';
    }

    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array
    {
        // في السندات والقيود: الحسابات الرئيسية للدفتر المساعد لا تُختار مباشرة، بل عبر أطرافها (عميل / مورد / موظف)
        $excludeControlAccounts = in_array($context, [self::CONTEXT_RECEIPT, self::CONTEXT_PAYMENT, self::CONTEXT_JOURNAL], true);

        $accounts = Account::query()
            ->with('parent')
            ->withPostedSums()
            ->where('is_active', true)
            ->where('is_transactional', true)
            ->when($excludeControlAccounts, fn ($q) => $q->whereNull('subledger_type'))
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('code', 'like', "{$query}%");
            })
            ->orderBy('code')
            ->limit($limit)
            ->get();

        return $accounts->map(function (Account $account) use ($query) {
            $parentDisplay = $account->parent
                ? "{$account->parent->code} - {$account->parent->name}"
                : 'دليل الحسابات';

            $rawBalance = $account->getCurrentBalance();
            $balance = $account->nature === AccountNature::Credit ? -$rawBalance : $rawBalance;

            return new PartySearchResult(
                key: "acc_{$account->id}",
                code: (string) $account->code,
                name: $account->name,
                typeKey: $this->getKey(),
                typeLabel: $account->subledger_type ? "حساب رئيسي ({$account->subledger_type->label()})" : $this->getLabel(),
                badgeColor: 'blue',
                accountId: $account->id,
                partyType: null,
                partyId: null,
                parentAccountName: $parentDisplay,
                requiresCostCenter: (bool) $account->requires_cost_center,
                statementType: 'account',
                statementId: $account->id,
                balance: round($balance, 4),
                balanceHint: $account->nature->label(),
                score: PartySearchResult::matchScore($query, [$account->code], [$account->name]),
            );
        })->all();
    }
}
