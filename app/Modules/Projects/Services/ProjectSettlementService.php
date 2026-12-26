<?php

declare(strict_types=1);

namespace App\Modules\Projects\Services;

use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\DocumentPostingService;
use App\Modules\Accounting\Services\Reporting\IncomeStatementService;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Projects\Enums\SettlementStatus;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectSettlement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * نصيب المشرفين من ربح كل مشروع على حدة.
 *
 * ما تُحسب عليه النسبة = ربح السنة ± فروق سنوات سبقت تسويتها − الخسارة المرحّلة.
 * النصيب مصروف على مركز تكلفة المشروع بتاريخ نهاية السنة، فيُخصم من ربح المنشأة قبل توزيع الفائض.
 */
class ProjectSettlementService
{
    public function __construct(
        protected IncomeStatementService $incomeStatement,
        protected AccountMappingService $mappings,
        protected DocumentPostingService $posting,
        protected SubledgerService $subledger
    ) {}

    /**
     * احتساب نصيب المشرفين دون حفظ
     *
     * @return array<string, mixed>
     */
    public function calculate(Project $project, FiscalYear $year): array
    {
        $approved = $this->approvedByYear($project);
        $previous = $this->previousSettlement($project, $year, $approved);

        $profit = $this->profitBeforeSupervisors($project, $year);
        $adjustments = $this->priorAdjustments($project, $approved);
        $adjustmentTotal = array_sum(array_column($adjustments, 'cents'));
        $loss = $this->cents($previous ? $previous->loss_carried_forward : $project->opening_loss);

        $result = $profit + $adjustmentTotal - $loss;
        $base = max(0, $result);
        $amount = (int) round($base * (float) $project->supervisors_percent / 100);

        return [
            'profit'                   => $profit / 100,
            'prior_adjustments'        => $adjustmentTotal / 100,
            'prior_adjustment_details' => array_map(fn (array $a): array => [
                'fiscal_year_id' => $a['fiscal_year_id'], 'name' => $a['name'], 'amount' => $a['cents'] / 100,
            ], $adjustments),
            'loss_brought_forward'     => $loss / 100,
            'base_amount'              => $base / 100,
            'supervisors_percent'      => (float) $project->supervisors_percent,
            'supervisors_amount'       => $amount / 100,
            'loss_carried_forward'     => max(0, -$result) / 100,
            'lines'                    => $this->splitAmount($project, $amount),
        ];
    }

    /**
     * اعتماد التسوية وإثبات قيدها
     */
    public function settle(Project $project, FiscalYear $year): ProjectSettlement
    {
        return DB::transaction(function () use ($project, $year): ProjectSettlement {
            $project = Project::query()->with('costCenter')->lockForUpdate()->findOrFail($project->id);
            $end = $year->end_date->toDateString();
            $this->assertYearIsOpen($year);

            $calculation = $this->calculate($project, $year);

            if ($calculation['supervisors_amount'] > 0 && $calculation['lines'] === []) {
                throw ValidationException::withMessages(['supervisors' => ['حدّد مشرفي المشروع وحصصهم أولاً.']]);
            }

            $settlement = ProjectSettlement::create([
                ...collect($calculation)->except('lines')->all(),
                'project_id'     => $project->id,
                'fiscal_year_id' => $year->id,
                'status'         => SettlementStatus::Approved,
                'approved_by'    => Auth::id(),
                'approved_at'    => now(),
            ]);
            $settlement->lines()->createMany($calculation['lines']);

            if ($calculation['supervisors_amount'] > 0) {
                $description = "نصيب مشرفي مشروع {$project->costCenter->name} من ربح {$year->name}";
                $payableId = $this->mappings->getAccountId('projects_supervisors_payable');

                $lines = [$this->posting->line(
                    $this->mappings->getAccountId('projects_supervisors_expense'),
                    $calculation['supervisors_amount'],
                    $description,
                    costCenterId: $project->cost_center_id
                )];
                foreach ($calculation['lines'] as $line) {
                    $lines[] = $this->posting->line($payableId, -$line['amount'], $description, $line['party_type'], $line['party_id']);
                }

                $entry = $this->posting->post($end, $description, $lines, EntrySource::Projects, ProjectSettlement::class, $settlement->id);
                $settlement->update(['journal_entry_id' => $entry->id]);
            }

            return $settlement->refresh();
        });
    }

    /**
     * إلغاء آخر تسوية للمشروع بقيد عكسي في تاريخها نفسه، ما لم يُصرف منها
     */
    public function cancel(ProjectSettlement $settlement, string $reason): ProjectSettlement
    {
        return DB::transaction(function () use ($settlement, $reason): ProjectSettlement {
            $settlement = ProjectSettlement::query()->with(['fiscalYear', 'project.costCenter', 'lines', 'journalEntry'])->lockForUpdate()->findOrFail($settlement->id);

            if ($settlement->status !== SettlementStatus::Approved) {
                throw ValidationException::withMessages(['settlement' => ['التسوية ملغاة من قبل.']]);
            }

            $end = $settlement->fiscalYear->end_date->toDateString();
            $hasLater = $settlement->project->approvedSettlements()
                ->whereHas('fiscalYear', fn ($q) => $q->whereDate('start_date', '>', $end))
                ->exists();
            if ($hasLater) {
                throw ValidationException::withMessages(['settlement' => ['للمشروع تسوية لسنة لاحقة بُنيت على هذه التسوية. ألغِها أولاً.']]);
            }

            $this->assertNotPaid($settlement);

            if ($settlement->journalEntry) {
                $this->assertYearIsOpen($settlement->fiscalYear);
                $reversal = $this->posting->reverse(
                    $settlement->journalEntry,
                    $end,
                    "إلغاء نصيب مشرفي مشروع {$settlement->project->costCenter->name} من ربح {$settlement->fiscalYear->name}",
                    EntrySource::Projects,
                    ProjectSettlement::class,
                    $settlement->id
                );
                $settlement->reversal_entry_id = $reversal->id;
            }

            $settlement->fill(['status' => SettlementStatus::Cancelled, 'cancel_reason' => $reason])->save();

            return $settlement->refresh();
        });
    }

    /**
     * صرف مستحقات مشرف، كلها أو جزء منها، بسند صرف
     *
     * @param array<string, mixed> $payment
     */
    public function paySupervisor(string $partyType, int $partyId, array $payment): Voucher
    {
        return DB::transaction(function () use ($partyType, $partyId, $payment): Voucher {
            $party = PartyRegistry::find($partyType, $partyId);
            if ($party === null) {
                throw ValidationException::withMessages(['party_id' => ['المشرف غير موجود.']]);
            }

            $party->newQuery()->whereKey($party->getKey())->lockForUpdate()->first();
            $due = $this->balanceOf($party::class, $partyId);
            $amount = $this->cents($payment['amount'] ?? $due / 100);
            $name = PartyRegistry::describe($party)['name'];

            if ($amount <= 0 || $amount > $due) {
                throw ValidationException::withMessages(['amount' => ["المستحق للمشرف {$name}: " . number_format($due / 100, 2) . '.']]);
            }

            return $this->posting->voucher(VoucherType::Payment, $payment, $name, "صرف نصيب المشرف {$name} من أرباح المشاريع", [[
                'account_id'  => $this->mappings->getAccountId('projects_supervisors_payable'),
                'amount'      => $amount / 100,
                'description' => 'نصيب مشرف من أرباح المشاريع',
                'party_type'  => $party::class,
                'party_id'    => (string) $partyId,
            ]]);
        });
    }

    /**
     * ما يمنع اعتبار ربح السنة نهائياً لهذا المشروع، أو null
     *
     * @param int|null $profit ربح السنة قبل نصيب المشرفين بأصغر وحدة، إن كان محسوباً من قبل
     */
    public function pendingReason(Project $project, FiscalYear $year, ?int $profit = null): ?string
    {
        if ((float) $project->supervisors_percent <= 0) {
            return null;
        }

        $settlement = $this->approvedByYear($project)[$year->id] ?? null;
        $profit ??= $this->profitBeforeSupervisors($project, $year);

        if ($settlement === null) {
            return $profit !== 0 ? "لم يُحسب نصيب مشرفي مشروع ({$project->costCenter->name}) من ربح {$year->name}." : null;
        }

        return $profit !== $this->cents($settlement->profit)
            ? "تغيّر ربح مشروع ({$project->costCenter->name}) بعد حساب نصيب مشرفيه. ألغِ التسوية وأعدها."
            : null;
    }

    /**
     * ربح مركز التكلفة للسنة قبل نصيب المشرفين المثبت عليه
     */
    protected function profitBeforeSupervisors(Project $project, FiscalYear $year): int
    {
        $net = $this->cents($this->incomeStatement->getIncomeStatement(
            $year->start_date->toDateString(),
            $year->end_date->toDateString(),
            false,
            $project->cost_center_id
        )['summary']['net_profit']);

        return $net + $this->cents($project->approvedSettlements()->where('fiscal_year_id', $year->id)->sum('supervisors_amount'));
    }

    /**
     * @return array<int, ProjectSettlement>
     */
    protected function approvedByYear(Project $project): array
    {
        return $project->approvedSettlements()->with('fiscalYear')->get()->keyBy('fiscal_year_id')->all();
    }

    /**
     * @param array<int, ProjectSettlement> $approved
     */
    protected function previousSettlement(Project $project, FiscalYear $year, array $approved): ?ProjectSettlement
    {
        $start = $year->start_date->toDateString();
        $ordered = collect($approved)->sortBy(fn (ProjectSettlement $s): string => $s->fiscalYear->end_date->toDateString());

        $blocking = $ordered->first(fn (ProjectSettlement $s): bool => $s->fiscalYear->end_date->toDateString() >= $start);
        if ($blocking !== null) {
            throw ValidationException::withMessages(['fiscal_year_id' => [
                $blocking->fiscal_year_id === $year->id
                    ? "سُوّي نصيب مشرفي المشروع لسنة ({$year->name}) من قبل."
                    : "سُوّيت سنة لاحقة ({$blocking->fiscalYear->name})، ولا يمكن تسوية سنة قبلها.",
            ]]);
        }

        $previous = $ordered->last();
        if ($previous === null) {
            return null;
        }

        // سنة فيها ربح أو خسارة لا تُتخطى لأن خسارتها تُغطى قبل نصيب المشرفين
        $between = FiscalYear::query()
            ->whereDate('start_date', '>', $previous->fiscalYear->end_date->toDateString())
            ->whereDate('end_date', '<', $start)
            ->orderBy('start_date')
            ->get();
        foreach ($between as $skipped) {
            if ($this->profitBeforeSupervisors($project, $skipped) !== 0) {
                throw ValidationException::withMessages(['fiscal_year_id' => ["سوِّ سنة ({$skipped->name}) أولاً."]]);
            }
        }

        return $previous;
    }

    /**
     * ما تغيّر في ربح سنوات سبقت تسويتها، يُسوّى مرة واحدة في التسوية الحالية
     *
     * @param array<int, ProjectSettlement> $approved
     * @return array<int, array{fiscal_year_id: int, name: string, cents: int}>
     */
    protected function priorAdjustments(Project $project, array $approved): array
    {
        $recognized = array_map(fn (ProjectSettlement $s): int => $this->cents($s->profit), $approved);
        foreach ($approved as $settlement) {
            foreach ($settlement->prior_adjustment_details ?? [] as $detail) {
                $recognized[$detail['fiscal_year_id']] += $this->cents($detail['amount']);
            }
        }

        $adjustments = [];
        foreach ($approved as $yearId => $settlement) {
            $difference = $this->profitBeforeSupervisors($project, $settlement->fiscalYear) - $recognized[$yearId];

            if ($difference !== 0) {
                $adjustments[] = ['fiscal_year_id' => $yearId, 'name' => $settlement->fiscalYear->name, 'cents' => $difference];
            }
        }

        return $adjustments;
    }

    /**
     * تقسيم النصيب على المشرفين بطريقة أكبر باقٍ حتى يطابق المجموع
     *
     * @return array<int, array{party_type: string, party_id: int, share_percent: float, amount: float}>
     */
    protected function splitAmount(Project $project, int $amount): array
    {
        $supervisors = $project->supervisors()->get()->values();
        if ($amount === 0 || $supervisors->isEmpty()) {
            return [];
        }

        $amounts = [];
        $remainders = [];
        foreach ($supervisors as $index => $supervisor) {
            $weighted = $amount * $this->cents($supervisor->share_percent);
            $amounts[$index] = intdiv($weighted, 10000);
            $remainders[$index] = $weighted % 10000;
        }

        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $amount - array_sum($amounts)) as $index) {
            $amounts[$index]++;
        }

        return $supervisors->map(fn ($supervisor, int $index): array => [
            'party_type'    => $supervisor->party_type,
            'party_id'      => $supervisor->party_id,
            'share_percent' => (float) $supervisor->share_percent,
            'amount'        => $amounts[$index] / 100,
        ])->all();
    }

    protected function assertYearIsOpen(FiscalYear $year): void
    {
        if (! FiscalYear::checkDate($year->end_date->toDateString())) {
            throw ValidationException::withMessages(['fiscal_year_id' => ["السنة ({$year->name}) مغلقة، ونصيب المشرفين يُثبت في آخر يوم منها."]]);
        }
    }

    protected function assertNotPaid(ProjectSettlement $settlement): void
    {
        foreach ($settlement->lines as $line) {
            if ($this->balanceOf($line->party_type, $line->party_id) < $this->cents($line->amount)) {
                $party = PartyRegistry::find($line->party_type, $line->party_id);
                $name = $party ? PartyRegistry::describe($party)['name'] : "#{$line->party_id}";

                throw ValidationException::withMessages(['settlement' => ["صُرف للمشرف {$name} من هذا النصيب. ألغِ سند الصرف قبل إلغاء التسوية."]]);
            }
        }
    }

    protected function balanceOf(string $partyClass, int $partyId): int
    {
        return $this->cents($this->subledger->balances(SubledgerType::ProjectSupervisor, [$partyId], null, $partyClass)[$partyId] ?? 0);
    }

    protected function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
