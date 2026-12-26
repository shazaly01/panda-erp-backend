<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Contracts\SurplusReadinessCheck;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\Reporting\IncomeStatementService;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Shareholding\Enums\DistributionStatus;
use App\Modules\Shareholding\Enums\SurplusLineType;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\SurplusDistribution;
use App\Modules\Shareholding\Models\SurplusPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * توزيع فائض السنة المالية.
 *
 * الفائض = صافي ربح السنة ± فروق سنوات سبق توزيعها − العجز المرحّل
 * ثم تُخصم بنود السياسة بنسبها، والباقي للأعضاء حسب (الأسهم × الشهور).
 * كل الحساب بالقرش كأعداد صحيحة حتى يطابق مجموع الأنصبة المبلغ الموزع تماماً.
 */
class SurplusDistributionService
{
    public function __construct(
        protected IncomeStatementService $incomeStatement,
        protected ShareLedgerService $ledger,
        protected MemberAccountingService $accounting,
        protected SubledgerService $subledger,
        protected SequenceService $sequences
    ) {}

    /**
     * احتساب التوزيع دون حفظ
     *
     * @return array<string, mixed>
     */
    public function calculate(FiscalYear $year, ?float $openingDeficit = null): array
    {
        $start = $year->start_date->toDateString();
        $end = $year->end_date->toDateString();

        $policy = SurplusPolicy::effectiveOn($end);
        if ($policy === null) {
            throw ValidationException::withMessages(['policy' => ['لا توجد سياسة توزيع سارية لهذه السنة. سجّل قرار التوزيع أولاً.']]);
        }

        $previous = $this->previousDistribution($year);

        $netProfit = $this->netProfit($start, $end);
        $adjustments = $this->priorAdjustments($year);
        $adjustmentTotal = array_sum(array_column($adjustments, 'cents'));
        $deficit = $this->cents($previous ? $previous->deficit_carried_forward : ($openingDeficit ?? 0));

        $result = $netProfit + $adjustmentTotal - $deficit;
        $surplus = max(0, $result);

        [$lines, $membersPool] = $this->splitSurplus($policy, $surplus);
        [$members, $totalShareMonths] = $this->splitMembersPool($start, $end, $membersPool);

        return [
            'fiscal_year_id'           => $year->id,
            'policy_id'                => $policy->id,
            'net_profit'               => $netProfit / 100,
            'prior_adjustments'        => $adjustmentTotal / 100,
            'prior_adjustment_details' => array_map(fn (array $a): array => [
                'fiscal_year_id' => $a['fiscal_year_id'], 'name' => $a['name'], 'amount' => $a['cents'] / 100,
            ], $adjustments),
            'deficit_brought_forward'  => $deficit / 100,
            'surplus'                  => $surplus / 100,
            'members_amount'           => $membersPool / 100,
            'total_share_months'       => $totalShareMonths,
            'deficit_carried_forward'  => max(0, -$result) / 100,
            'lines'                    => $lines,
            'members'                  => $members,
        ];
    }

    /**
     * حفظ الاحتساب كمسودة، أو إعادة احتساب المسودة القائمة للسنة نفسها
     */
    public function saveDraft(FiscalYear $year, ?float $openingDeficit = null): SurplusDistribution
    {
        return DB::transaction(function () use ($year, $openingDeficit): SurplusDistribution {
            FiscalYear::query()->whereKey($year->id)->lockForUpdate()->first();
            $calculation = $this->calculate($year, $openingDeficit);

            $distribution = SurplusDistribution::query()
                ->where('fiscal_year_id', $year->id)
                ->where('status', DistributionStatus::Draft->value)
                ->first() ?? new SurplusDistribution([
                    'number'     => $this->sequences->generateNumber('shr_distribution', null, null, $year->end_date->toDateString()),
                    'status'     => DistributionStatus::Draft,
                    'created_by' => Auth::id(),
                ]);

            $distribution->fill(collect($calculation)->except(['lines', 'members'])->all())->save();
            $distribution->lines()->delete();
            $distribution->members()->delete();
            $distribution->lines()->createMany($calculation['lines']);
            $distribution->members()->createMany($calculation['members']);

            return $distribution->refresh();
        });
    }

    /**
     * اعتماد التوزيع بقرار الجمعية العمومية وإثبات قيده
     *
     * @param array{decision_ref: string, decision_date: string, entry_date: string} $decision
     */
    public function approve(SurplusDistribution $distribution, array $decision): SurplusDistribution
    {
        return DB::transaction(function () use ($distribution, $decision): SurplusDistribution {
            $distribution = $this->lock($distribution, DistributionStatus::Draft);
            $year = $distribution->fiscalYear;
            $end = $year->end_date->toDateString();

            if ($decision['entry_date'] < $end) {
                throw ValidationException::withMessages(['entry_date' => ["تاريخ القيد لا يسبق نهاية السنة الموزعة ({$end})."]]);
            }

            $blockers = $this->readinessBlockers($year);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['fiscal_year_id' => $blockers]);
            }

            $this->assertStillCurrent($distribution, $year);

            $entryId = null;
            if ((float) $distribution->surplus > 0) {
                $entryId = $this->postDistributionEntry($distribution, $decision['entry_date'])->id;
            }

            $distribution->update([
                'status'           => DistributionStatus::Approved,
                'decision_ref'     => $decision['decision_ref'],
                'decision_date'    => $decision['decision_date'],
                'entry_date'       => $decision['entry_date'],
                'journal_entry_id' => $entryId,
                'approved_by'      => Auth::id(),
                'approved_at'      => now(),
            ]);

            return $distribution->refresh();
        });
    }

    /**
     * إلغاء آخر توزيع معتمد بقيد عكسي، ما لم يُصرف منه شيء
     */
    public function cancel(SurplusDistribution $distribution, string $reason, string $date): SurplusDistribution
    {
        return DB::transaction(function () use ($distribution, $reason, $date): SurplusDistribution {
            $distribution = $this->lock($distribution, DistributionStatus::Approved);

            $hasLater = SurplusDistribution::query()
                ->approved()
                ->whereHas('fiscalYear', fn ($q) => $q->whereDate('start_date', '>', $distribution->fiscalYear->end_date->toDateString()))
                ->exists();
            if ($hasLater) {
                throw ValidationException::withMessages(['distribution' => ['يوجد توزيع معتمد لسنة لاحقة بُني على هذا التوزيع. ألغِه أولاً.']]);
            }

            if ($date < $distribution->entry_date->toDateString()) {
                throw ValidationException::withMessages(['date' => ['تاريخ الإلغاء يسبق تاريخ قيد التوزيع.']]);
            }

            $this->assertNothingSpent($distribution);

            $reversalId = $distribution->journalEntry
                ? $this->accounting->reverse($distribution->journalEntry, $date, "إلغاء توزيع الفائض {$distribution->number}", SurplusDistribution::class, $distribution->id)->id
                : null;

            $distribution->update([
                'status'            => DistributionStatus::Cancelled,
                'reversal_entry_id' => $reversalId,
                'cancel_reason'     => $reason,
            ]);

            return $distribution->refresh();
        });
    }

    /**
     * صرف الأرباح المستحقة لأعضاء محددين أو لكل من له رصيد، بسند صرف واحد
     *
     * @param array<string, mixed> $payment
     * @param array<int, int> $memberIds فارغة = كل المستحقين
     */
    public function payDividends(array $payment, array $memberIds = [], ?float $amount = null): Voucher
    {
        return DB::transaction(function () use ($payment, $memberIds, $amount): Voucher {
            $members = Member::query()
                ->withTrashed()
                ->when($memberIds !== [], fn ($q) => $q->whereIn('id', $memberIds))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $balances = array_filter(
                array_map(fn (float $b): float => round($b, 2), $this->subledger->balances(SubledgerType::MemberDividend, $members->keys()->all())),
                fn (float $balance): bool => $balance > 0
            );

            if ($balances === []) {
                throw ValidationException::withMessages(['member_ids' => ['لا توجد أرباح مستحقة للصرف.']]);
            }

            if ($amount !== null) {
                if (count($balances) !== 1 || $amount > reset($balances)) {
                    throw ValidationException::withMessages(['amount' => ['الصرف الجزئي لعضو واحد وبما لا يتجاوز المستحق له.']]);
                }
                $balances = [array_key_first($balances) => round($amount, 2)];
            }

            ksort($balances);
            $accountId = $this->accounting->accountId('dividends_payable');
            $lines = [];
            foreach ($balances as $memberId => $balance) {
                $lines[] = [
                    'account_id'  => $accountId,
                    'amount'      => $balance,
                    'description' => "أرباح أسهم - {$members[$memberId]->name}",
                    'party_type'  => Member::class,
                    'party_id'    => (string) $memberId,
                ];
            }

            $payee = count($balances) === 1 ? $members[array_key_first($balances)]->name : 'المساهمون';

            return $this->accounting->voucher(VoucherType::Payment, $payment, $payee, 'صرف أرباح الأسهم', $lines);
        });
    }

    /**
     * آخر توزيع معتمد قبل السنة، مع رفض تخطي سنة أو التوزيع قبل سنة موزعة
     */
    protected function previousDistribution(FiscalYear $year): ?SurplusDistribution
    {
        $start = $year->start_date->toDateString();

        $approved = SurplusDistribution::query()->approved()->with('fiscalYear')->get()
            ->sortBy(fn (SurplusDistribution $d): string => $d->fiscalYear->end_date->toDateString())
            ->values();

        $blocking = $approved->first(fn (SurplusDistribution $d): bool => $d->fiscalYear->end_date->toDateString() >= $start);
        if ($blocking !== null) {
            throw ValidationException::withMessages(['fiscal_year_id' => [
                $blocking->fiscal_year_id === $year->id
                    ? "فائض السنة ({$year->name}) وُزّع بالتوزيع {$blocking->number}."
                    : "وُزّع فائض سنة لاحقة ({$blocking->fiscalYear->name})، ولا يمكن توزيع سنة قبلها.",
            ]]);
        }

        $previous = $approved->last();
        if ($previous === null) {
            return null;
        }

        $skipped = FiscalYear::query()
            ->whereDate('start_date', '>', $previous->fiscalYear->end_date->toDateString())
            ->whereDate('end_date', '<', $start)
            ->orderBy('start_date')
            ->first();
        if ($skipped !== null) {
            throw ValidationException::withMessages(['fiscal_year_id' => ["اعتمد نتيجة السنة ({$skipped->name}) أولاً، حتى لو كانت خسارة، ليُرحّل أثرها."]]);
        }

        return $previous;
    }

    /**
     * ما تغيّر في أرباح سنوات سبق توزيعها (مستند متأخر أو تعديل)، يُسوّى مرة واحدة في التوزيع الحالي
     *
     * @return array<int, array{fiscal_year_id: int, name: string, cents: int}>
     */
    protected function priorAdjustments(FiscalYear $year): array
    {
        $approved = SurplusDistribution::query()->approved()->with('fiscalYear')->get();

        $recognized = [];
        foreach ($approved as $distribution) {
            $recognized[$distribution->fiscal_year_id] = ($recognized[$distribution->fiscal_year_id] ?? 0) + $this->cents($distribution->net_profit);
            foreach ($distribution->prior_adjustment_details ?? [] as $detail) {
                $recognized[$detail['fiscal_year_id']] = ($recognized[$detail['fiscal_year_id']] ?? 0) + $this->cents($detail['amount']);
            }
        }

        $adjustments = [];
        foreach ($approved as $distribution) {
            $priorYear = $distribution->fiscalYear;
            $current = $this->netProfit($priorYear->start_date->toDateString(), $priorYear->end_date->toDateString());
            $difference = $current - $recognized[$priorYear->id];

            if ($difference !== 0) {
                $adjustments[] = ['fiscal_year_id' => $priorYear->id, 'name' => $priorYear->name, 'cents' => $difference];
            }
        }

        return $adjustments;
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: int} بنود السياسة ثم نصيب الأعضاء بالقرش
     */
    protected function splitSurplus(SurplusPolicy $policy, int $surplus): array
    {
        if ($surplus === 0) {
            return [[], 0];
        }

        $lines = [];
        $toGeneralReserve = 0;
        $allocated = 0;

        foreach ($policy->lines()->get() as $line) {
            $amount = (int) round($surplus * (float) $line->percent / 100);
            $allocated += $amount;

            // الاحتياطي القانوني يتوقف عند بلوغه رأس المال، والزيادة تتحول للاحتياطي العام
            if ($line->type === SurplusLineType::LegalReserve) {
                $capital = $this->creditBalance($this->accounting->accountId('member_capital'));
                $room = max(0, $capital - $this->creditBalance((int) $line->account_id));
                $toGeneralReserve += max(0, $amount - $room);
                $amount = min($amount, $room);
            }

            $lines[] = [
                'name'       => $line->name,
                'type'       => $line->type->value,
                'percent'    => (float) $line->percent,
                'amount'     => $amount / 100,
                'account_id' => (int) $line->account_id,
                'sort_order' => (int) $line->sort_order,
            ];
        }

        $remainder = $surplus - $allocated;
        $membersPool = (int) round($remainder * (float) $policy->members_percent / 100);
        $toGeneralReserve += $remainder - $membersPool;

        if ($toGeneralReserve > 0) {
            $lines[] = [
                'name'       => 'الاحتياطي العام',
                'type'       => SurplusLineType::GeneralReserve->value,
                'percent'    => null,
                'amount'     => $toGeneralReserve / 100,
                'account_id' => $this->accounting->accountId('general_reserve'),
                'sort_order' => 999,
            ];
        }

        return [$lines, $membersPool];
    }

    /**
     * تقسيم نصيب الأعضاء بطريقة أكبر باقٍ: لا يزيد المجموع ولا ينقص قرشاً
     *
     * @return array{0: array<int, array{member_id: int, shares_at_end: int, share_months: int, amount: float}>, 1: int}
     */
    protected function splitMembersPool(string $start, string $end, int $pool): array
    {
        $holdings = $this->ledger->shareMonths($start, $end);
        $total = array_sum(array_column($holdings, 'share_months'));

        if ($pool > 0 && $total === 0) {
            throw ValidationException::withMessages(['members' => ['لا توجد أسهم مكتملة خلال السنة لتوزيع الفائض عليها.']]);
        }

        $amounts = [];
        $remainders = [];
        foreach ($holdings as $memberId => $holding) {
            $weighted = $pool * $holding['share_months'];
            $amounts[$memberId] = $total > 0 ? intdiv($weighted, $total) : 0;
            $remainders[$memberId] = $total > 0 ? $weighted % $total : 0;
        }

        $left = $pool - array_sum($amounts);
        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $left) as $memberId) {
            $amounts[$memberId]++;
        }

        $members = [];
        foreach ($holdings as $memberId => $holding) {
            $members[] = ['member_id' => $memberId, ...$holding, 'amount' => $amounts[$memberId] / 100];
        }

        return [$members, $total];
    }

    protected function postDistributionEntry(SurplusDistribution $distribution, string $date)
    {
        $description = "توزيع فائض {$distribution->fiscalYear->name} - {$distribution->number}";
        $dividendsAccountId = $this->accounting->accountId('dividends_payable');

        $entryLines = [$this->accounting->line($this->accounting->retainedEarningsAccountId(), (float) $distribution->surplus, $description)];

        foreach ($distribution->lines()->get() as $line) {
            $entryLines[] = $this->accounting->line((int) $line->account_id, -(float) $line->amount, "{$line->name} - {$distribution->number}");
        }

        foreach ($distribution->members()->get() as $member) {
            $entryLines[] = $this->accounting->line($dividendsAccountId, -(float) $member->amount, $description, (int) $member->member_id);
        }

        return $this->accounting->post($date, $description, $entryLines, SurplusDistribution::class, $distribution->id);
    }

    /**
     * ما راجعته الجمعية العمومية هو ما يُعتمد: أي تغيّر في الأرقام بعد المسودة يستلزم إعادة الاحتساب
     */
    protected function assertStillCurrent(SurplusDistribution $distribution, FiscalYear $year): void
    {
        $openingDeficit = (float) $distribution->deficit_brought_forward;
        $fresh = $this->calculate($year, $openingDeficit);

        $snapshot = fn (iterable $rows, string $key): array => collect($rows)
            ->map(fn ($row): string => $row[$key] . '=' . $this->cents($row['amount']))
            ->sort()->values()->all();

        $isSame = $this->cents($fresh['net_profit']) === $this->cents($distribution->net_profit)
            && $this->cents($fresh['surplus']) === $this->cents($distribution->surplus)
            && $this->cents($fresh['deficit_carried_forward']) === $this->cents($distribution->deficit_carried_forward)
            && $fresh['policy_id'] === $distribution->policy_id
            && $snapshot($fresh['lines'], 'name') === $snapshot($distribution->lines()->get(), 'name')
            && $snapshot($fresh['members'], 'member_id') === $snapshot($distribution->members()->get(), 'member_id');

        if (! $isSame) {
            throw ValidationException::withMessages(['distribution' => ['تغيّرت الأرقام بعد إعداد المسودة. أعد الاحتساب وراجعه قبل الاعتماد.']]);
        }
    }

    protected function assertNothingSpent(SurplusDistribution $distribution): void
    {
        $members = $distribution->members()->with('member')->get();
        $balances = $this->subledger->balances(SubledgerType::MemberDividend, $members->pluck('member_id')->all());

        foreach ($members as $row) {
            if ($this->cents($balances[$row->member_id] ?? 0) < $this->cents($row->amount)) {
                throw ValidationException::withMessages(['distribution' => ["صُرفت أرباح للعضو {$row->member->name}. ألغِ سندات الصرف قبل إلغاء التوزيع."]]);
            }
        }

        foreach ($distribution->lines()->with('account')->get() as $line) {
            if ($this->creditBalance((int) $line->account_id) < $this->cents($line->amount)) {
                throw ValidationException::withMessages(['distribution' => ["صُرف من بند ({$line->name}). ألغِ سندات الصرف قبل إلغاء التوزيع."]]);
            }
        }
    }

    /**
     * ما يمنع اعتماد التوزيع الآن (مثل مشروع لم يُحسب نصيب مشرفيه)
     *
     * @return array<int, string>
     */
    public function blockers(SurplusDistribution $distribution): array
    {
        return $this->readinessBlockers($distribution->fiscalYear);
    }

    /**
     * @return array<int, string>
     */
    protected function readinessBlockers(FiscalYear $year): array
    {
        $blockers = [];
        foreach (app()->tagged(SurplusReadinessCheck::TAG) as $check) {
            array_push($blockers, ...$check->blockers($year));
        }

        return $blockers;
    }

    protected function netProfit(string $from, string $to): int
    {
        return $this->cents($this->incomeStatement->getIncomeStatement($from, $to)['summary']['net_profit']);
    }

    protected function creditBalance(int $accountId): int
    {
        return $this->cents(-Account::withTrashed()->findOrFail($accountId)->getCurrentBalance());
    }

    protected function lock(SurplusDistribution $distribution, DistributionStatus $expected): SurplusDistribution
    {
        $locked = SurplusDistribution::query()->with('fiscalYear')->lockForUpdate()->findOrFail($distribution->id);

        if ($locked->status !== $expected) {
            throw ValidationException::withMessages(['distribution' => ["حالة التوزيع {$locked->number}: {$locked->status->label()}."]]);
        }

        return $locked;
    }

    protected function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
