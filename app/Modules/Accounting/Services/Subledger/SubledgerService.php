<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Subledger;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Purchasing\Enums\BillStatus;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Support\Facades\DB;

/**
 * المصدر الوحيد لأرصدة الأطراف المساعدة (عملاء / موردين / سلف موظفين).
 * الرصيد يُحسب دائماً من سطور القيود المرحّلة على الحسابات الرئيسية للدور، بطبيعة الدور:
 * العميل والسلفة: موجب = مستحق للمنشأة. المورد: موجب = مستحق على المنشأة.
 */
class SubledgerService
{
    /**
     * @var array<string, array<int, int>>
     */
    protected array $accountIdsCache = [];

    /**
     * أرصدة مجموعة أطراف في استعلام واحد (لنتائج البحث والقوائم)
     *
     * @param array<int, int|string> $partyIds
     * @param string|null $partyClass فئة الطرف للأدوار التي تقبل أكثر من فئة (الافتراضي الفئة الأساسية للدور)
     * @return array<int, float> [party_id => balance]
     */
    public function balances(SubledgerType $role, array $partyIds, ?string $asOfDate = null, ?string $partyClass = null): array
    {
        $accountIds = $this->accountIdsFor($role);

        if (empty($accountIds) || empty($partyIds)) {
            return [];
        }

        $rows = $this->postedLines($accountIds, $asOfDate)
            ->where('journal_entry_details.party_type', $partyClass ?? $role->partyClass())
            ->whereIn('journal_entry_details.party_id', array_map('strval', $partyIds))
            ->groupBy('journal_entry_details.party_id')
            ->selectRaw('journal_entry_details.party_id, SUM(journal_entry_details.debit) as total_debit, SUM(journal_entry_details.credit) as total_credit')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $balances[(int) $row->party_id] = $this->signed((float) $row->total_debit, (float) $row->total_credit, $role->nature());
        }

        return $balances;
    }

    public function balance(SubledgerType $role, int $partyId, ?string $asOfDate = null): float
    {
        return $this->balances($role, [$partyId], $asOfDate)[$partyId] ?? 0.0;
    }

    /**
     * ميزان الدفتر المساعد لدور كامل: رصيد كل طرف + الرصيد غير الموزّع، ومجموعهما = رصيد الحسابات الرئيسية في الشجرة
     *
     * @return array{role: string, role_label: string, as_of: ?string, parties: array<int, array<string, mixed>>, unassigned_balance: float, total_balance: float}
     */
    public function trialBalance(SubledgerType $role, ?string $asOfDate = null, bool $hideZero = true): array
    {
        $accountIds = $this->accountIdsFor($role);
        $nature = $role->nature();

        $parties = [];
        $unassigned = 0.0;

        if (!empty($accountIds)) {
            $rows = $this->postedLines($accountIds, $asOfDate)
                ->groupBy('journal_entry_details.party_type', 'journal_entry_details.party_id')
                ->selectRaw('journal_entry_details.party_type, journal_entry_details.party_id, SUM(journal_entry_details.debit) as total_debit, SUM(journal_entry_details.credit) as total_credit')
                ->get();

            $models = [];
            foreach ($role->partyClasses() as $partyClass) {
                $ids = $rows->where('party_type', $partyClass)->pluck('party_id')->map(fn ($id): int => (int) $id)->all();
                $models[$partyClass] = empty($ids) ? collect() : $partyClass::query()
                    ->when(method_exists($partyClass, 'bootSoftDeletes'), fn ($q) => $q->withTrashed())
                    ->whereIn('id', $ids)
                    ->get()
                    ->keyBy('id');
            }

            foreach ($rows as $row) {
                $balance = $this->signed((float) $row->total_debit, (float) $row->total_credit, $nature);

                if ($row->party_type === null || !isset($models[$row->party_type])) {
                    $unassigned = round($unassigned + $balance, 4);
                    continue;
                }

                if ($hideZero && abs($balance) < 0.0001) {
                    continue;
                }

                $model = $models[$row->party_type]->get((int) $row->party_id);
                $display = $model ? PartyRegistry::describe($model) : ['name' => "#{$row->party_id}", 'code' => (string) $row->party_id];

                $parties[] = [
                    'party_type'   => PartyRegistry::keyOf($row->party_type),
                    'party_id'     => (int) $row->party_id,
                    'code'         => $display['code'],
                    'name'         => $display['name'],
                    'total_debit'  => round((float) $row->total_debit, 4),
                    'total_credit' => round((float) $row->total_credit, 4),
                    'balance'      => $balance,
                ];
            }
        }

        usort($parties, fn (array $a, array $b): int => $b['balance'] <=> $a['balance']);

        $partiesTotal = round(array_sum(array_column($parties, 'balance')), 4);

        return [
            'role'               => $role->value,
            'role_label'         => $role->label(),
            'nature'             => $nature->label(),
            'as_of'              => $asOfDate,
            'parties'            => $parties,
            'unassigned_balance' => $unassigned,
            'total_balance'      => round($partiesTotal + $unassigned, 4),
        ];
    }

    /**
     * المستندات المفتوحة للطرف لتخصيص السداد عليها في السندات (الأقدم أولاً):
     * العميل: فواتير المبيعات المرحّلة غير المسددة بالكامل. المورد: فواتير المشتريات المرحّلة غير المسددة بالكامل.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openDocuments(SubledgerType $role, int $partnerId): array
    {
        return match ($role) {
            SubledgerType::Receivable => SalesInvoice::query()
                ->where('partner_id', $partnerId)
                ->where('posting_status', 'posted')
                ->where('status', '!=', 'cancelled')
                ->where('remaining_amount', '>', 0.009)
                ->orderBy('invoice_date')
                ->orderBy('id')
                ->get(['id', 'invoice_number', 'invoice_date', 'due_date', 'total_amount', 'paid_amount', 'remaining_amount'])
                ->map(fn (SalesInvoice $invoice): array => [
                    'reference_type' => SalesInvoice::class,
                    'reference_id'   => $invoice->id,
                    'number'         => $invoice->invoice_number,
                    'date'           => $invoice->invoice_date?->format('Y-m-d'),
                    'due_date'       => $invoice->due_date ? (string) $invoice->due_date : null,
                    'total_amount'   => (float) $invoice->total_amount,
                    'paid_amount'    => (float) $invoice->paid_amount,
                    'remaining'      => (float) $invoice->remaining_amount,
                ])->all(),

            SubledgerType::Payable => PurchaseBill::query()
                ->where('supplier_id', $partnerId)
                ->whereIn('status', [BillStatus::POSTED->value, BillStatus::PARTIALLY_PAID->value])
                ->where('remaining_amount', '>', 0.009)
                ->orderBy('bill_date')
                ->orderBy('id')
                ->get(['id', 'bill_number', 'bill_date', 'due_date', 'total_amount', 'paid_amount', 'remaining_amount'])
                ->map(fn (PurchaseBill $bill): array => [
                    'reference_type' => PurchaseBill::class,
                    'reference_id'   => $bill->id,
                    'number'         => $bill->bill_number,
                    'date'           => $bill->bill_date ? substr((string) $bill->bill_date, 0, 10) : null,
                    'due_date'       => $bill->due_date ? substr((string) $bill->due_date, 0, 10) : null,
                    'total_amount'   => (float) $bill->total_amount,
                    'paid_amount'    => (float) $bill->paid_amount,
                    'remaining'      => (float) $bill->remaining_amount,
                ])->all(),

            default => [],
        };
    }

    /**
     * @return array<int, int>
     */
    public function accountIdsFor(SubledgerType $role): array
    {
        return $this->accountIdsCache[$role->value] ??= Account::where('subledger_type', $role->value)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    protected function postedLines(array $accountIds, ?string $asOfDate)
    {
        return DB::table('journal_entry_details')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_entry_id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.status', EntryStatus::Posted->value)
            ->whereIn('journal_entry_details.account_id', $accountIds)
            ->when($asOfDate, fn ($q) => $q->where('journal_entries.date', '<=', $asOfDate));
    }

    protected function signed(float $debit, float $credit, AccountNature $nature): float
    {
        return round($nature === AccountNature::Debit ? ($debit - $credit) : ($credit - $debit), 4);
    }
}
