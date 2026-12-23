<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\SearchProviders;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\Subledger\PartnerAccountResolver;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Models\Partner;

class PartnerSearchProvider implements PartySearchProviderInterface
{
    public function __construct(
        protected PartnerAccountResolver $accountResolver,
        protected SubledgerService $subledgerService
    ) {}

    public function getKey(): string
    {
        return 'partner';
    }

    public function getLabel(): string
    {
        return 'جهات التعامل (عملاء وموردين)';
    }

    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array
    {
        // البحث يشمل الشركاء غير النشطين والموقوفين أيضاً: يجب أن يبقى تحصيل ديونهم وسداد مستحقاتهم ممكناً.
        // المنع من التعامل الجديد معهم يتم في فواتير البيع والشراء وليس في السندات وكشوف الحساب.
        $partners = Partner::query()
            ->where(function ($q) {
                $q->where('is_customer', true)->orWhere('is_supplier', true);
            })
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('commercial_name', 'like', "%{$query}%")
                  ->orWhere('partner_code', 'like', "{$query}%")
                  ->orWhere('tax_number', 'like', "{$query}%")
                  ->orWhere('phone', 'like', "%{$query}%");
            })
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [PartnerStatus::ACTIVE->value])
            ->orderBy('name')
            ->limit($limit)
            ->get();

        if ($partners->isEmpty()) {
            return [];
        }

        $ids = $partners->pluck('id')->all();
        $receivableBalances = $this->subledgerService->balances(SubledgerType::Receivable, $ids);
        $payableBalances = $this->subledgerService->balances(SubledgerType::Payable, $ids);

        $accountLabels = [];
        $results = [];

        foreach ($partners as $partner) {
            $statusLabel = $partner->status === PartnerStatus::ACTIVE ? null : match ($partner->status) {
                PartnerStatus::BLOCKED  => 'موقوف',
                PartnerStatus::INACTIVE => 'غير نشط',
                default                 => null,
            };

            $baseScore = PartySearchResult::matchScore(
                $query,
                [$partner->partner_code, $partner->phone, $partner->tax_number],
                [$partner->name, $partner->commercial_name]
            ) - ($statusLabel ? 5 : 0);

            if ($partner->is_customer) {
                $accountId = $this->accountResolver->tryReceivableAccountId($partner);
                $balance = $receivableBalances[$partner->id] ?? 0.0;

                $results[] = new PartySearchResult(
                    key: "partner_cust_{$partner->id}",
                    code: (string) $partner->partner_code,
                    name: $partner->name . ($partner->is_supplier ? ' (عميل)' : ''),
                    typeKey: 'customer',
                    typeLabel: 'عميل',
                    badgeColor: 'emerald',
                    accountId: $accountId,
                    partyType: Partner::class,
                    partyId: (string) $partner->id,
                    parentAccountName: $this->accountLabel($accountId, $accountLabels, 'العملاء / ذمم مدينة'),
                    statementType: 'customer',
                    statementId: $partner->id,
                    balance: $balance,
                    balanceHint: $balance > 0 ? 'عليه' : ($balance < 0 ? 'له' : null),
                    statusLabel: $statusLabel,
                    disabled: $accountId === null,
                    disabledReason: $accountId === null ? 'لم يُضبط حساب ذمم العملاء في التوجيه المحاسبي' : null,
                    phone: $partner->phone,
                    score: $baseScore + ($context === self::CONTEXT_RECEIPT ? 15 : 0),
                );
            }

            if ($partner->is_supplier) {
                $accountId = $this->accountResolver->tryPayableAccountId($partner);
                $balance = $payableBalances[$partner->id] ?? 0.0;

                $results[] = new PartySearchResult(
                    key: "partner_supp_{$partner->id}",
                    code: (string) $partner->partner_code,
                    name: $partner->name . ($partner->is_customer ? ' (مورد)' : ''),
                    typeKey: 'supplier',
                    typeLabel: 'مورد',
                    badgeColor: 'amber',
                    accountId: $accountId,
                    partyType: Partner::class,
                    partyId: (string) $partner->id,
                    parentAccountName: $this->accountLabel($accountId, $accountLabels, 'الموردين / ذمم دائنة'),
                    statementType: 'supplier',
                    statementId: $partner->id,
                    balance: $balance,
                    balanceHint: $balance > 0 ? 'له' : ($balance < 0 ? 'عليه' : null),
                    statusLabel: $statusLabel,
                    disabled: $accountId === null,
                    disabledReason: $accountId === null ? 'لم يُضبط حساب ذمم الموردين في التوجيه المحاسبي' : null,
                    phone: $partner->phone,
                    score: $baseScore + ($context === self::CONTEXT_PAYMENT ? 15 : 0),
                );
            }
        }

        return $results;
    }

    /**
     * @param array<int, string> $cache
     */
    protected function accountLabel(?int $accountId, array &$cache, string $fallback): string
    {
        if ($accountId === null) {
            return $fallback;
        }

        if (!isset($cache[$accountId])) {
            $account = Account::select(['id', 'code', 'name'])->find($accountId);
            $cache[$accountId] = $account ? "{$account->code} - {$account->name}" : $fallback;
        }

        return $cache[$accountId];
    }
}
