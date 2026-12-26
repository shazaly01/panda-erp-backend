<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Enums\RequestStatus;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\MemberRequest;
use App\Modules\Shareholding\Models\ShareMovement;
use App\Modules\Shareholding\Models\ShareSubscription;
use App\Modules\Shareholding\Models\ShareTerms;
use App\Modules\Shareholding\Models\SurplusDistribution;

class ShareholdingReportService
{
    public function __construct(
        protected SubledgerService $subledger,
        protected MemberAccountingService $accounting
    ) {}

    /**
     * أرقام اليوم في شاشة واحدة
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $terms = ShareTerms::effectiveOn(today()->toDateString());
        $open = ShareSubscription::query()->where('status', SubscriptionStatus::Open->value)->get();
        $pending = MemberRequest::query()->where('status', RequestStatus::Pending->value);

        return [
            'members' => [
                'total'     => Member::query()->count(),
                'by_status' => Member::query()->toBase()->whereNull('deleted_at')->groupBy('status')->selectRaw('status, COUNT(*) as total')->pluck('total', 'status'),
            ],
            'shares' => [
                'total'         => (int) ShareMovement::query()->sum('shares'),
                'current_value' => $terms ? (float) $terms->share_value : null,
                'entry_fee'     => $terms ? (float) $terms->entry_fee : null,
            ],
            'balances' => [
                'capital'         => $this->total(SubledgerType::ShareCapital),
                'legal_reserve'   => $this->accountBalance('legal_reserve'),
                'general_reserve' => $this->accountBalance('general_reserve'),
                'dividends_due'   => $this->total(SubledgerType::MemberDividend),
                'redemption_due'  => $this->total(SubledgerType::ShareRedemption),
            ],
            'open_subscriptions' => [
                'count'     => $open->count(),
                'remaining' => round($open->sum(fn (ShareSubscription $s): float => $s->sharesRemaining() + $s->feeRemaining()), 2),
            ],
            'pending_requests' => [
                'count'   => (clone $pending)->count(),
                'overdue' => (clone $pending)->whereDate('decision_due_date', '<', today())->count(),
            ],
            'last_distribution' => SurplusDistribution::query()->approved()->with('fiscalYear')->latest('entry_date')->first()?->only(['id', 'number', 'surplus', 'members_amount']),
        ];
    }

    /**
     * ملخص عضو واحد
     *
     * @return array<string, float|int>
     */
    public function memberSummary(Member $member): array
    {
        $shares = $member->sharesBalance();
        $total = (int) ShareMovement::query()->sum('shares');

        return [
            'shares'            => $shares,
            'ownership_percent' => $total > 0 ? round($shares / $total * 100, 2) : 0,
            'paid_capital'      => $this->accounting->balance(SubledgerType::ShareCapital, $member),
            'remaining_due'     => round($member->subscriptions()
                ->where('status', SubscriptionStatus::Open->value)
                ->get()
                ->sum(fn (ShareSubscription $s): float => $s->sharesRemaining() + $s->feeRemaining()), 2),
            'dividends_due'     => $this->accounting->balance(SubledgerType::MemberDividend, $member),
            'redemption_due'    => $this->accounting->balance(SubledgerType::ShareRedemption, $member),
            'debts'             => $this->accounting->debts($member),
        ];
    }

    /**
     * مطابقة سجل الأسهم بالحسابات: لكل عضو قيمة أسهمه المكتملة وما دفعه في سهم لم يكتمل = رصيده في رأس المال
     *
     * @return array<string, mixed>
     */
    public function reconciliation(): array
    {
        $registered = ShareMovement::query()
            ->toBase()
            ->groupBy('member_id')
            ->selectRaw('member_id, SUM(shares * unit_value) as amount')
            ->pluck('amount', 'member_id')
            ->map(fn ($amount): float => (float) $amount)
            ->all();

        $subscriptions = ShareSubscription::query()
            ->where('status', '!=', SubscriptionStatus::Cancelled->value)
            ->withSum('movements as shares_completed', 'shares')
            ->get();

        foreach ($subscriptions as $subscription) {
            $partial = (float) $subscription->shares_paid - (int) $subscription->shares_completed * (float) $subscription->share_value;
            $registered[$subscription->member_id] = ($registered[$subscription->member_id] ?? 0.0) + $partial;
        }

        $trial = $this->subledger->trialBalance(SubledgerType::ShareCapital);
        $ledger = array_column($trial['parties'], 'balance', 'party_id');

        $names = Member::withTrashed()->pluck('name', 'id');
        $differences = [];
        foreach (array_unique([...array_keys($registered), ...array_keys($ledger)]) as $memberId) {
            $inRegister = round($registered[$memberId] ?? 0.0, 2);
            $inLedger = round((float) ($ledger[$memberId] ?? 0.0), 2);

            if ($inRegister !== $inLedger) {
                $differences[] = [
                    'member_id'   => $memberId,
                    'member_name' => $names[$memberId] ?? "#{$memberId}",
                    'register'    => $inRegister,
                    'ledger'      => $inLedger,
                    'difference'  => round($inLedger - $inRegister, 2),
                ];
            }
        }

        return [
            'is_matched'     => $differences === [] && abs($trial['unassigned_balance']) < 0.005,
            'register_total' => round(array_sum($registered), 2),
            'ledger_total'   => round($trial['total_balance'], 2),
            'unassigned'     => round($trial['unassigned_balance'], 2),
            'differences'    => $differences,
        ];
    }

    protected function total(SubledgerType $role): float
    {
        return round($this->subledger->trialBalance($role)['total_balance'], 2);
    }

    protected function accountBalance(string $key): float
    {
        return round(0 - Account::withTrashed()->findOrFail($this->accounting->accountId($key))->getCurrentBalance(), 2);
    }
}
