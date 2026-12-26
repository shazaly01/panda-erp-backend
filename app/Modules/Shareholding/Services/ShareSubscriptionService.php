<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherDetail;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Enums\MovementType;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareMovement;
use App\Modules\Shareholding\Models\ShareSubscription;
use App\Modules\Shareholding\Models\ShareTerms;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * شراء الأسهم وسدادها على دفعات
 */
class ShareSubscriptionService
{
    public function __construct(
        protected ShareLedgerService $ledger,
        protected MemberAccountingService $accounting,
        protected SubledgerService $subledger,
        protected SequenceService $sequences
    ) {}

    /**
     * اشتراك جديد بسعر يومه، مع دفعة أولى اختيارية
     *
     * @param array{member_id: int, date: string, shares_count: int, notes?: ?string, payment?: ?array<string, mixed>} $data
     */
    public function create(array $data): ShareSubscription
    {
        return DB::transaction(function () use ($data): ShareSubscription {
            $member = Member::query()->lockForUpdate()->findOrFail($data['member_id']);
            $this->assertCanHoldShares($member);

            $terms = $this->termsOn($data['date']);

            if ($member->left_at && $data['date'] < $member->left_at->toDateString()) {
                throw ValidationException::withMessages(['date' => ['التاريخ يسبق خروج العضو من عضويته السابقة.']]);
            }

            $this->ledger->assertDateIsOpen($data['date']);
            $this->ledger->assertOwnershipLimit($member, (int) $data['shares_count'], $terms, addsToTotal: true);

            $subscription = $this->open($member, $terms, $data['date'], (int) $data['shares_count'], $data['notes'] ?? null);

            if (! empty($data['payment'])) {
                $this->pay($subscription, $data['payment'] + ['date' => $data['date']]);
            }

            return $subscription->refresh();
        });
    }

    /**
     * المطلوب في شراء جديد قبل حفظه، وأثر المبلغ المدفوع على الأسهم
     *
     * @return array<string, float|int>
     */
    public function quote(Member $member, string $date, int $shares, ?float $amount = null): array
    {
        $this->assertCanHoldShares($member);
        $terms = $this->termsOn($date);
        $this->ledger->assertOwnershipLimit($member, $shares, $terms, addsToTotal: true);

        return $this->quoteSubscription(new ShareSubscription([
            'shares_count' => $shares,
            'share_value'  => $terms->share_value,
            'entry_fee'    => $member->owesEntryFee() ? $terms->entry_fee : 0,
            'shares_paid'  => 0,
            'fee_paid'     => 0,
        ]), $amount);
    }

    /**
     * المتبقي على اشتراك قائم، وكم سهماً يكتمل إذا دُفع هذا المبلغ
     *
     * @return array<string, float|int>
     */
    public function quoteSubscription(ShareSubscription $subscription, ?float $amount = null): array
    {
        $fee = $subscription->feeRemaining();
        $due = round($fee + $subscription->sharesRemaining(), 2);
        $amount = round($amount ?? $due, 2);

        if ($amount > $due) {
            throw ValidationException::withMessages(['amount' => ['المبلغ أكبر من المتبقي على العضو (' . number_format($due, 2) . ').']]);
        }

        $value = $this->cents($subscription->share_value);
        $before = $this->cents($subscription->shares_paid);
        $after = $before + max(0, $this->cents($amount) - $this->cents($fee));

        return [
            'share_value'      => (float) $subscription->share_value,
            'shares_count'     => (int) $subscription->shares_count,
            'shares_total'     => $subscription->sharesTotal(),
            'entry_fee'        => (float) $subscription->entry_fee,
            'due'              => $due,
            'amount'           => $amount,
            'fee_part'         => min($amount, $fee),
            'remaining_after'  => round($due - $amount, 2),
            'completes_shares' => $value > 0 ? intdiv($after, $value) - intdiv($before, $value) : 0,
            'completed_after'  => $value > 0 ? intdiv($after, $value) : 0,
            'partial_after'    => $value > 0 ? ($after % $value) / 100 : 0,
        ];
    }

    /**
     * سداد دفعة بسند قبض مُرحّل: الرسوم أولاً ثم قيمة الأسهم
     *
     * @param array<string, mixed> $payment
     */
    public function pay(ShareSubscription $subscription, array $payment): Voucher
    {
        return DB::transaction(function () use ($subscription, $payment): Voucher {
            $subscription = ShareSubscription::query()->with('member')->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->status !== SubscriptionStatus::Open) {
                throw ValidationException::withMessages(['subscription' => ["الاشتراك {$subscription->number} {$subscription->status->label()} ولا يقبل سداداً."]]);
            }

            if ($payment['date'] < $subscription->date->toDateString()) {
                throw ValidationException::withMessages(['date' => ['تاريخ السداد قبل تاريخ الاشتراك.']]);
            }

            $amount = round((float) $payment['amount'], 2);
            $due = round($subscription->feeRemaining() + $subscription->sharesRemaining(), 2);

            if ($amount > $due) {
                throw ValidationException::withMessages(['amount' => ['المبلغ أكبر من المتبقي على العضو (' . number_format($due, 2) . ').']]);
            }

            $feePart = min($amount, $subscription->feeRemaining());
            $sharesPart = round($amount - $feePart, 2);
            $reference = [
                'party_type'     => Member::class,
                'party_id'       => (string) $subscription->member_id,
                'reference_type' => ShareSubscription::class,
                'reference_id'   => $subscription->id,
            ];

            $lines = [];
            if ($feePart > 0) {
                $lines[] = ['account_id' => $this->accounting->accountId('entry_fees'), 'amount' => $feePart, 'description' => "رسوم دخول - {$subscription->number}"] + $reference;
            }
            if ($sharesPart > 0) {
                $lines[] = ['account_id' => $this->accounting->accountId('member_capital'), 'amount' => $sharesPart, 'description' => "قيمة أسهم - {$subscription->number}"] + $reference;
            }

            return $this->accounting->voucher(
                VoucherType::Receipt,
                $payment,
                $subscription->member->name,
                "سداد اشتراك أسهم {$subscription->number}",
                $lines
            );
        });
    }

    /**
     * إلغاء اشتراك لم يُدفع فيه شيء
     */
    public function cancel(ShareSubscription $subscription): ShareSubscription
    {
        return DB::transaction(function () use ($subscription): ShareSubscription {
            $subscription = ShareSubscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->status !== SubscriptionStatus::Open || (float) $subscription->shares_paid > 0 || (float) $subscription->fee_paid > 0) {
                throw ValidationException::withMessages(['subscription' => ['يُلغى الاشتراك فقط إذا لم يُدفع فيه شيء. ألغِ سندات القبض أولاً.']]);
            }

            $subscription->update(['status' => SubscriptionStatus::Cancelled, 'updated_by' => Auth::id()]);

            return $subscription;
        });
    }

    /**
     * رسوم دخول على من صار عضواً باستلام أسهم من غيره
     */
    public function chargeEntryFee(Member $member, string $date): ?ShareSubscription
    {
        $terms = ShareTerms::effectiveOn($date);

        if ($terms === null || (float) $terms->entry_fee <= 0 || ! $member->owesEntryFee()) {
            return null;
        }

        return $this->open($member, $terms, $date, 0, 'رسوم دخول عضو استلم أسهمه بالتنازل');
    }

    /**
     * أعضاء ما قبل استخدام النظام بأسهمهم وما دفعوه، بقيد افتتاحي واحد.
     * الحساب المقابل هو الحساب المسجل فيه رأس مالهم حالياً، فلا يتكرر رأس المال.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return Collection<int, ShareSubscription>
     */
    public function importOpening(array $rows, string $asOf, int $offsetAccountId): Collection
    {
        return DB::transaction(function () use ($rows, $asOf, $offsetAccountId): Collection {
            $capitalAccountId = $this->accounting->accountId('member_capital');
            $subscriptions = collect();
            $lines = [];
            $total = 0.0;

            foreach ($rows as $index => $row) {
                $paid = round((float) ($row['paid_amount'] ?? $row['shares_count'] * $row['share_value']), 2);

                if ($row['date'] > $asOf || $paid > round($row['shares_count'] * $row['share_value'], 2)) {
                    throw ValidationException::withMessages([
                        "members.{$index}" => ['تاريخ الأسهم بعد تاريخ الرصيد الافتتاحي، أو المدفوع أكبر من قيمة الأسهم.'],
                    ]);
                }

                $member = ! empty($row['member_id'])
                    ? Member::query()->lockForUpdate()->findOrFail($row['member_id'])
                    : $this->createMember($row);
                $this->assertCanHoldShares($member);

                $subscription = ShareSubscription::create([
                    'number'       => $this->sequences->generateNumber('shr_subscription', null, null, $asOf),
                    'member_id'    => $member->id,
                    'date'         => $row['date'],
                    'shares_count' => $row['shares_count'],
                    'share_value'  => $row['share_value'],
                    'opening_paid' => $paid,
                    'status'       => SubscriptionStatus::Open,
                    'notes'        => 'رصيد افتتاحي',
                    'created_by'   => Auth::id(),
                ]);

                $this->syncFromVouchers($subscription);
                $subscriptions->push($subscription);
                $total += $paid;
                $lines[] = $this->accounting->line($capitalAccountId, -$paid, "رصيد أسهم افتتاحي - {$subscription->number}", $member->id);
            }

            if ($total > 0) {
                $entry = $this->accounting->post(
                    $asOf,
                    'أرصدة أسهم الأعضاء الافتتاحية',
                    [$this->accounting->line($offsetAccountId, $total, 'نقل رأس مال الأعضاء إلى حساباتهم'), ...$lines],
                    ShareSubscription::class,
                    $subscriptions->first()->id,
                    EntrySource::OpeningBalance
                );

                ShareSubscription::query()->whereIn('id', $subscriptions->pluck('id'))->update(['journal_entry_id' => $entry->id]);
            }

            return $subscriptions;
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createMember(array $data): Member
    {
        return Member::create([
            ...collect($data)->only((new Member())->getFillable())->except(['member_number', 'status', 'joined_at', 'left_at'])->all(),
            'member_number' => $this->sequences->generateNumber('shr_member'),
            'status'        => MemberStatus::Pending,
            'created_by'    => Auth::id(),
        ]);
    }

    /**
     * إعادة احتساب المدفوع والأسهم المكتملة من سندات القبض المرحّلة.
     * السهم يُثبت في تاريخ السند الذي أكمل قيمته، وما لم يتغير من الحركات لا يُمس.
     */
    public function syncFromVouchers(ShareSubscription $subscription): void
    {
        DB::transaction(function () use ($subscription): void {
            $subscription = ShareSubscription::query()->with('member')->lockForUpdate()->findOrFail($subscription->id);

            [$feePaid, $payments] = $this->postedPayments($subscription);
            $sharesPaid = array_sum(array_column($payments, 'cents'));

            if ($subscription->status === SubscriptionStatus::Cancelled) {
                if ($sharesPaid !== $this->cents($subscription->shares_paid) || $feePaid !== $this->cents($subscription->fee_paid)) {
                    throw ValidationException::withMessages(['subscription' => ["الاشتراك {$subscription->number} مغلق ولا يمكن تغيير سداده."]]);
                }

                return;
            }

            if ($sharesPaid > $this->cents($subscription->sharesTotal()) || $feePaid > $this->cents($subscription->entry_fee)) {
                throw ValidationException::withMessages(['amount' => ["المدفوع يتجاوز المستحق على الاشتراك {$subscription->number}."]]);
            }

            $this->applyIssues($subscription, $this->completedShares($subscription, $payments));

            $isPaid = $sharesPaid === $this->cents($subscription->sharesTotal()) && $feePaid === $this->cents($subscription->entry_fee);
            $subscription->update([
                'shares_paid' => $sharesPaid / 100,
                'fee_paid'    => $feePaid / 100,
                'status'      => $isPaid ? SubscriptionStatus::Completed : SubscriptionStatus::Open,
                'updated_by'  => Auth::id(),
            ]);

            $this->ledger->refreshMembership($subscription->member);
        });
    }

    protected function open(Member $member, ShareTerms $terms, string $date, int $shares, ?string $notes): ShareSubscription
    {
        $fee = $member->owesEntryFee() ? (float) $terms->entry_fee : 0.0;

        // من خرج ثم عاد يبدأ عضوية جديدة
        if ($member->status === MemberStatus::Left) {
            $member->update(['status' => MemberStatus::Pending, 'joined_at' => null]);
        }

        return ShareSubscription::create([
            'number'         => $this->sequences->generateNumber('shr_subscription', null, null, $date),
            'member_id'      => $member->id,
            'share_terms_id' => $terms->id,
            'date'           => $date,
            'shares_count'   => $shares,
            'share_value'    => $terms->share_value,
            'entry_fee'      => $fee,
            'status'         => SubscriptionStatus::Open,
            'notes'          => $notes,
            'created_by'     => Auth::id(),
        ]);
    }

    protected function termsOn(string $date): ShareTerms
    {
        return ShareTerms::effectiveOn($date) ?? throw ValidationException::withMessages([
            'date' => ['لا توجد قيمة سهم معتمدة في هذا التاريخ. سجّل قرار قيمة السهم أولاً.'],
        ]);
    }

    protected function assertCanHoldShares(Member $member): void
    {
        if ($member->status === MemberStatus::Suspended) {
            throw ValidationException::withMessages(['member_id' => ["العضو {$member->name} موقوف ولا يمكنه امتلاك أسهم جديدة."]]);
        }
    }

    /**
     * @return array{0: int, 1: array<int, array{voucher_id: ?int, date: string, cents: int}>}
     */
    protected function postedPayments(ShareSubscription $subscription): array
    {
        $payments = [];
        if ((float) $subscription->opening_paid > 0) {
            $payments[] = ['voucher_id' => null, 'date' => $subscription->date->toDateString(), 'cents' => $this->cents($subscription->opening_paid)];
        }

        $capitalAccounts = $this->subledger->accountIdsFor(SubledgerType::ShareCapital);
        $feePaid = 0;

        $lines = VoucherDetail::query()
            ->with('voucher')
            ->where('reference_type', ShareSubscription::class)
            ->where('reference_id', $subscription->id)
            ->whereHas('voucher', fn ($q) => $q->where('status', VoucherStatus::Posted->value))
            ->get()
            ->sortBy(fn (VoucherDetail $line): array => [$line->voucher->date->toDateString(), $line->voucher_id, $line->id]);

        foreach ($lines as $line) {
            if ($line->voucher->type !== VoucherType::Receipt || $line->party_type !== Member::class || (int) $line->party_id !== (int) $subscription->member_id) {
                throw ValidationException::withMessages(['subscription' => ["سداد الاشتراك {$subscription->number} يكون بسند قبض باسم العضو نفسه."]]);
            }

            if ($line->voucher->date->lt($subscription->date)) {
                throw ValidationException::withMessages(['date' => ["تاريخ السداد يسبق تاريخ الاشتراك {$subscription->number}."]]);
            }

            if (in_array((int) $line->account_id, $capitalAccounts, true)) {
                $payments[] = ['voucher_id' => (int) $line->voucher_id, 'date' => $line->voucher->date->toDateString(), 'cents' => $this->cents($line->amount)];
            } else {
                $feePaid += $this->cents($line->amount);
            }
        }

        return [$feePaid, $payments];
    }

    /**
     * عدد الأسهم التي أكملت كل دفعة قيمتها
     *
     * @param array<int, array{voucher_id: ?int, date: string, cents: int}> $payments
     * @return array<int, array{voucher_id: ?int, date: string, shares: int}>
     */
    protected function completedShares(ShareSubscription $subscription, array $payments): array
    {
        $unit = $this->cents($subscription->share_value);
        $paid = 0;
        $issued = 0;
        $result = [];

        foreach ($payments as $payment) {
            $paid += $payment['cents'];
            $completed = $unit > 0 ? intdiv($paid, $unit) : 0;

            if ($completed > $issued) {
                $result[] = ['voucher_id' => $payment['voucher_id'], 'date' => $payment['date'], 'shares' => $completed - $issued];
                $issued = $completed;
            }
        }

        return $result;
    }

    /**
     * @param array<int, array{voucher_id: ?int, date: string, shares: int}> $desired
     */
    protected function applyIssues(ShareSubscription $subscription, array $desired): void
    {
        $existing = $subscription->movements()->orderBy('id')->get()->all();
        $kept = 0;

        while (isset($existing[$kept], $desired[$kept]) && $this->matches($existing[$kept], $desired[$kept])) {
            $kept++;
        }

        foreach (array_reverse(array_slice($existing, $kept)) as $movement) {
            $this->ledger->revokeIssue($movement);
        }

        foreach (array_slice($desired, $kept) as $issue) {
            $type = $issue['voucher_id'] === null ? MovementType::Opening : MovementType::Issue;
            $this->ledger->issue($subscription, $type, $issue['shares'], $issue['date'], $issue['voucher_id']);
        }
    }

    /**
     * @param array{voucher_id: ?int, date: string, shares: int} $issue
     */
    protected function matches(ShareMovement $movement, array $issue): bool
    {
        return $movement->voucher_id === $issue['voucher_id']
            && $movement->shares === $issue['shares']
            && $movement->effective_date->toDateString() === $issue['date'];
    }

    protected function cents(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
