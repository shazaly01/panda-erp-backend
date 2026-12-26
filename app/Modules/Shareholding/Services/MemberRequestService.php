<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Enums\RequestStatus;
use App\Modules\Shareholding\Enums\RequestType;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\MemberRequest;
use App\Modules\Shareholding\Models\ShareTerms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * التنازل عن الأسهم وإنهاء العضوية، بقرار مجلس الإدارة
 */
class MemberRequestService
{
    public function __construct(
        protected ShareLedgerService $ledger,
        protected ShareSubscriptionService $subscriptions,
        protected MemberAccountingService $accounting,
        protected SequenceService $sequences
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): MemberRequest
    {
        return DB::transaction(function () use ($data): MemberRequest {
            $type = RequestType::from($data['type']);
            $member = Member::query()->lockForUpdate()->findOrFail($data['member_id']);

            if (in_array($member->status, [MemberStatus::Left, MemberStatus::Suspended], true)) {
                throw ValidationException::withMessages(['member_id' => ["العضو {$member->name} {$member->status->label()}."]]);
            }

            if ($member->requests()->where('status', RequestStatus::Pending->value)->exists()) {
                throw ValidationException::withMessages(['member_id' => ['للعضو طلب آخر بانتظار القرار.']]);
            }

            if ($type === RequestType::Transfer && (int) $data['shares_count'] > $member->sharesBalance()) {
                throw ValidationException::withMessages(['shares_count' => ["أسهم العضو المكتملة {$member->sharesBalance()} فقط."]]);
            }

            return MemberRequest::create([
                'number'            => $this->sequences->generateNumber('shr_request', null, null, $data['request_date']),
                'type'              => $type,
                'member_id'         => $member->id,
                'to_member_id'      => $type === RequestType::Transfer ? $data['to_member_id'] : null,
                'shares_count'      => $type === RequestType::Transfer ? $data['shares_count'] : null,
                'request_date'      => $data['request_date'],
                'reason'            => $data['reason'] ?? null,
                'status'            => RequestStatus::Pending,
                'decision_due_date' => $type === RequestType::Resignation
                    ? CarbonImmutable::parse($data['request_date'])->addMonthsNoOverflow((int) config('shareholding.resignation_decision_months'))->toDateString()
                    : null,
                'created_by'        => Auth::id(),
            ]);
        });
    }

    /**
     * @param array{decision_ref: string, decision_date: string, effective_date?: ?string, settlement_amount?: ?float, decision_notes?: ?string} $decision
     */
    public function approve(MemberRequest $request, array $decision): MemberRequest
    {
        return DB::transaction(function () use ($request, $decision): MemberRequest {
            $request = $this->lock($request, RequestStatus::Pending);
            $effectiveDate = $decision['effective_date'] ?? $decision['decision_date'];

            $request->fill([
                'status'         => RequestStatus::Approved,
                'decision_ref'   => $decision['decision_ref'],
                'decision_date'  => $decision['decision_date'],
                'decision_notes' => $decision['decision_notes'] ?? null,
                'decided_by'     => Auth::id(),
                'effective_date' => $effectiveDate,
            ])->save();

            match ($request->type) {
                RequestType::Transfer  => $this->executeTransfer($request, $effectiveDate),
                // المفصول تُعلّق أسهمه فقط: لا تُسوّى ولا تُصادر إلا بقرار مستقل عبر settle
                RequestType::Expulsion => $request->member->update(['status' => MemberStatus::Suspended]),
                default                => $this->executeExit($request, $effectiveDate, $decision['settlement_amount'] ?? null),
            };

            return $request->refresh();
        });
    }

    /**
     * قرار تسوية أسهم المفصول: المبلغ صريح، وما لا يُرد يذهب للاحتياطي القانوني
     *
     * @param array{decision_ref: string, decision_date: string, effective_date?: ?string, settlement_amount: float, decision_notes?: ?string} $decision
     */
    public function settle(MemberRequest $request, array $decision): MemberRequest
    {
        return DB::transaction(function () use ($request, $decision): MemberRequest {
            $request = $this->lock($request, RequestStatus::Approved);

            if ($request->type !== RequestType::Expulsion) {
                throw ValidationException::withMessages(['request' => ['التسوية المستقلة لطلبات الفصل فقط.']]);
            }

            $effectiveDate = $decision['effective_date'] ?? $decision['decision_date'];
            $request->fill([
                'status'         => RequestStatus::Settled,
                'decision_ref'   => $decision['decision_ref'],
                'decision_date'  => $decision['decision_date'],
                'decision_notes' => $decision['decision_notes'] ?? $request->decision_notes,
                'decided_by'     => Auth::id(),
                'effective_date' => $effectiveDate,
            ])->save();

            $this->executeExit($request, $effectiveDate, (float) $decision['settlement_amount']);

            return $request->refresh();
        });
    }

    /**
     * @param array{decision_ref?: ?string, decision_date?: ?string, decision_notes?: ?string} $decision
     */
    public function reject(MemberRequest $request, array $decision): MemberRequest
    {
        return $this->close($request, RequestStatus::Rejected, $decision);
    }

    public function cancel(MemberRequest $request): MemberRequest
    {
        return $this->close($request, RequestStatus::Cancelled, []);
    }

    /**
     * رد قيمة الأسهم لمن خرج، كلها أو على دفعات، بسند صرف
     *
     * @param array<string, mixed> $payment
     */
    public function payRedemption(MemberRequest $request, array $payment): Voucher
    {
        return DB::transaction(function () use ($request, $payment): Voucher {
            $member = Member::query()->lockForUpdate()->findOrFail($request->member_id);
            $due = $this->accounting->balance(SubledgerType::ShareRedemption, $member);
            $amount = round((float) ($payment['amount'] ?? $due), 2);

            if ($amount <= 0 || $amount > $due) {
                throw ValidationException::withMessages(['amount' => ['المستحق للعضو من قيمة أسهمه: ' . number_format($due, 2) . '.']]);
            }

            return $this->accounting->voucher(VoucherType::Payment, $payment, $member->name, "رد قيمة أسهم - {$request->number}", [[
                'account_id'  => $this->accounting->accountId('redemption_payable'),
                'amount'      => $amount,
                'description' => "رد قيمة أسهم - {$request->number}",
                'party_type'  => Member::class,
                'party_id'    => (string) $member->id,
            ]]);
        });
    }

    protected function executeTransfer(MemberRequest $request, string $date): void
    {
        $from = Member::query()->lockForUpdate()->findOrFail($request->member_id);
        $to = Member::query()->lockForUpdate()->findOrFail($request->to_member_id);

        $debts = $this->accounting->debts($from);
        if ($debts > 0) {
            throw ValidationException::withMessages(['member_id' => ["لا يمكن التنازل قبل أن يسدد العضو ما عليه: " . number_format($debts, 2) . '.']]);
        }

        if ($to->status === MemberStatus::Suspended) {
            throw ValidationException::withMessages(['to_member_id' => ["العضو {$to->name} موقوف ولا يمكنه استلام أسهم."]]);
        }

        $this->ledger->assertOwnershipLimit($to, (int) $request->shares_count, ShareTerms::effectiveOn($date), addsToTotal: false);

        $this->subscriptions->chargeEntryFee($to, $date);
        if ($to->status === MemberStatus::Left) {
            $to->update(['status' => MemberStatus::Pending]);
        }

        $amount = $this->ledger->transfer($request, $date);
        $capital = $this->accounting->accountId('member_capital');
        $description = "تنازل عن {$request->shares_count} سهم من {$from->name} إلى {$to->name} - {$request->number}";

        $entry = $this->accounting->post($date, $description, [
            $this->accounting->line($capital, $amount, $description, $from->id),
            $this->accounting->line($capital, -$amount, $description, $to->id),
        ], MemberRequest::class, $request->id);

        $request->update(['paid_value' => $amount, 'journal_entry_id' => $entry->id]);

        $this->ledger->refreshMembership($to);

        // من تنازل عن كل أسهمه وليس له اشتراك قيد السداد انتهت عضويته
        $hasOpenSubscription = $from->subscriptions()->where('status', SubscriptionStatus::Open->value)->exists();
        if ($from->sharesBalance() === 0 && ! $hasOpenSubscription) {
            $from->update(['status' => MemberStatus::Left, 'left_at' => $date]);
        } else {
            $this->ledger->refreshMembership($from);
        }
    }

    /**
     * خروج العضو: يستحق ما دفعه في أسهمه على الأكثر، ويُرد خلال المهلة المحددة
     */
    protected function executeExit(MemberRequest $request, string $date, ?float $settlementAmount): void
    {
        $member = Member::query()->lockForUpdate()->findOrFail($request->member_id);
        $paid = $this->accounting->balance(SubledgerType::ShareCapital, $member);
        $settlement = round($settlementAmount ?? $paid, 2);

        if ($settlement > $paid) {
            throw ValidationException::withMessages([
                'settlement_amount' => ['لا يُرد للعضو أكثر مما دفعه في أسهمه: ' . number_format($paid, 2) . '.'],
            ]);
        }

        $this->ledger->withdrawAll($request, $date);
        $member->subscriptions()
            ->where('status', SubscriptionStatus::Open->value)
            ->update(['status' => SubscriptionStatus::Cancelled->value, 'updated_by' => Auth::id()]);

        $entryId = null;
        if ($paid > 0) {
            $description = "{$request->type->label()} العضو {$member->name} - {$request->number}";

            // ما لا يُرد: نصيب من خسائر رأس المال عند الاستقالة أو الوفاة، واحتياطي عند الفصل
            $differenceAccountId = $request->type === RequestType::Expulsion
                ? $this->accounting->accountId('legal_reserve')
                : $this->accounting->retainedEarningsAccountId();

            $entryId = $this->accounting->post($date, $description, [
                $this->accounting->line($this->accounting->accountId('member_capital'), $paid, $description, $member->id),
                $this->accounting->line($this->accounting->accountId('redemption_payable'), -$settlement, $description, $member->id),
                $this->accounting->line($differenceAccountId, -round($paid - $settlement, 2), $description),
            ], MemberRequest::class, $request->id)->id;
        }

        $member->update(['status' => MemberStatus::Left, 'left_at' => $date]);

        $request->update([
            'paid_value'          => $paid,
            'settlement_amount'   => $settlement,
            'settlement_due_date' => CarbonImmutable::parse($date)->addMonthsNoOverflow((int) config('shareholding.redemption_months'))->toDateString(),
            'journal_entry_id'    => $entryId,
        ]);
    }

    protected function lock(MemberRequest $request, RequestStatus $expected): MemberRequest
    {
        $locked = MemberRequest::query()->with('member')->lockForUpdate()->findOrFail($request->id);

        if ($locked->status !== $expected) {
            throw ValidationException::withMessages(['request' => ["حالة الطلب {$locked->number}: {$locked->status->label()}."]]);
        }

        return $locked;
    }

    /**
     * @param array<string, mixed> $decision
     */
    protected function close(MemberRequest $request, RequestStatus $status, array $decision): MemberRequest
    {
        return DB::transaction(function () use ($request, $status, $decision): MemberRequest {
            $request = $this->lock($request, RequestStatus::Pending);
            $request->update([
                'status'         => $status,
                'decision_ref'   => $decision['decision_ref'] ?? null,
                'decision_date'  => $decision['decision_date'] ?? null,
                'decision_notes' => $decision['decision_notes'] ?? null,
                'decided_by'     => Auth::id(),
            ]);

            return $request;
        });
    }
}
