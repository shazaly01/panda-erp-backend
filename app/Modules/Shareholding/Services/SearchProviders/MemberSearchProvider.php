<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services\SearchProviders;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Models\Member;

/**
 * ظهور المساهمين في بحث السندات وكشوف الحساب.
 * القبض منهم من شاشة الأسهم وحدها لأنها تعرف الاشتراك الذي يُسدَّد.
 */
class MemberSearchProvider implements PartySearchProviderInterface
{
    public function __construct(
        protected SubledgerService $subledger
    ) {}

    public function getKey(): string
    {
        return 'member';
    }

    public function getLabel(): string
    {
        return 'مساهم';
    }

    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array
    {
        $members = Member::query()
            ->where(function ($q) use ($query): void {
                $q->where('name', 'like', "%{$query}%")
                    ->orWhere('member_number', 'like', "%{$query}%")
                    ->orWhere('national_id', $query)
                    ->orWhere('phone', 'like', "%{$query}%");
            })
            ->orderBy('name')
            ->limit($limit)
            ->get();

        if ($members->isEmpty()) {
            return [];
        }

        $account = AccountMapping::with('account')
            ->where('key', 'shareholding_dividends_payable')
            ->whereNull('branch_id')
            ->first()?->account;

        $balances = $this->subledger->balances(SubledgerType::MemberDividend, $members->pluck('id')->all());

        $disabledReason = match (true) {
            $context === self::CONTEXT_RECEIPT => 'سداد الأسهم يُسجَّل من شاشة شراء الأسهم',
            $account === null                  => 'لم يُضبط حساب أرباح المساهمين في التوجيه المحاسبي',
            default                            => null,
        };

        return $members->map(function (Member $member) use ($account, $balances, $disabledReason, $query): PartySearchResult {
            $balance = $balances[$member->id] ?? 0.0;

            return new PartySearchResult(
                key: "member_{$member->id}",
                code: $member->member_number,
                name: $member->name,
                typeKey: $this->getKey(),
                typeLabel: $this->getLabel(),
                badgeColor: 'teal',
                accountId: $account?->id,
                partyType: Member::class,
                partyId: (string) $member->id,
                parentAccountName: $account ? "{$account->code} - {$account->name}" : 'أرباح المساهمين',
                statementType: 'member',
                statementId: $member->id,
                balance: $balance,
                balanceHint: $balance > 0 ? 'له' : ($balance < 0 ? 'عليه' : null),
                statusLabel: $member->status !== MemberStatus::Active ? $member->status->label() : null,
                disabled: $disabledReason !== null,
                disabledReason: $disabledReason,
                phone: $member->phone,
                score: PartySearchResult::matchScore($query, [$member->member_number, $member->national_id, $member->phone], [$member->name]),
            );
        })->all();
    }
}
