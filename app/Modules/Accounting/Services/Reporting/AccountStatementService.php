<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntryDetail;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class AccountStatementService
{
    /**
     * استخراج كشف الحساب الشامل
     */
    public function getStatement(
        int $accountId,
        string $fromDate,
        string $toDate,
        ?int $costCenterId = null,
        ?string $partyType = null,
        ?int $partyId = null,
        bool $includeDrafts = false // [جديد] خيار تضمين المسودات
    ): array {
        // 1. جلب معلومات الحساب لمعرفة طبيعته
        $account = Account::findOrFail($accountId);
        $nature = $account->nature;

        $scope = [
            'account_ids'    => [$accountId],
            'cost_center_id' => $costCenterId,
            'party_type'     => $partyType,
            'party_id'       => $partyId,
        ];

        $report = $this->buildStatement($scope, $fromDate, $toDate, $nature, $includeDrafts, false);

        $report = [
            'account_info' => [
                'name'   => $account->name,
                'code'   => $account->code,
                'nature' => $nature->label(),
            ],
            ...$report,
        ];

        // حساب رئيسي بدفتر مساعد: إظهار ما هو موزّع على الأطراف وما بقي غير موزّع حتى يطابق المجموع رصيد الحساب
        if ($account->subledger_type instanceof SubledgerType && !($partyType && $partyId)) {
            $unassignedClosing = $this->closingBalance(
                [...$scope, 'unassigned_only' => true],
                $toDate,
                $nature,
                $includeDrafts
            );

            $report['subledger'] = [
                'type'               => $account->subledger_type->value,
                'type_label'         => $account->subledger_type->label(),
                'assigned_balance'   => round($report['summary']['closing_balance'] - $unassignedClosing, 4),
                'unassigned_balance' => $unassignedClosing,
            ];
        }

        return $report;
    }

    /**
     * كشف حساب طرف مساعد (عميل / مورد / موظف) عبر كل الحسابات الرئيسية لأدواره المحددة،
     * فيبقى الكشف صحيحاً حتى لو تغيّر الحساب الخاص بالطرف خلال الفترة.
     * عند تمرير أكثر من دور (مثل عميل ومورد) يُحسب الرصيد الصافي (مقاصة) بطبيعة مدينة.
     *
     * @param array<int, SubledgerType> $roles
     */
    public function getPartyStatement(
        string $partyType,
        int $partyId,
        array $roles,
        string $fromDate,
        string $toDate,
        ?int $costCenterId = null,
        bool $includeDrafts = false
    ): array {
        $partyClass = PartyRegistry::normalize($partyType);
        $party = PartyRegistry::find($partyClass, $partyId);

        if ($party === null) {
            throw ValidationException::withMessages([
                'target_id' => ['الطرف المحدد غير موجود.'],
            ]);
        }

        $roleValues = array_map(fn (SubledgerType $role): string => $role->value, $roles);
        $accountIds = Account::whereIn('subledger_type', $roleValues)->pluck('id')->all();

        if (empty($accountIds)) {
            throw ValidationException::withMessages([
                'target_type' => ['لا يوجد حساب رئيسي مُعرّف لهذا النوع في دليل الحسابات (راجع إعداد الدفتر المساعد للحسابات).'],
            ]);
        }

        $nature = count($roles) === 1 ? $roles[0]->nature() : AccountNature::Debit;
        $display = PartyRegistry::describe($party);

        $report = $this->buildStatement([
            'account_ids'    => $accountIds,
            'cost_center_id' => $costCenterId,
            'party_type'     => $partyClass,
            'party_id'       => $partyId,
        ], $fromDate, $toDate, $nature, $includeDrafts, true);

        return [
            'account_info' => [
                'name'   => $display['name'],
                'code'   => $display['code'],
                'nature' => $nature->label(),
            ],
            'party_info' => [
                'type'       => PartyRegistry::keyOf($partyClass),
                'id'         => $partyId,
                'name'       => $display['name'],
                'code'       => $display['code'],
                'roles'      => $roleValues,
                'role_label' => implode(' + ', array_map(fn (SubledgerType $role): string => $role->label(), $roles)),
            ],
            ...$report,
        ];
    }

    /**
     * الرصيد الختامي لنطاق محدد حتى تاريخ معين (شاملاً اليوم)
     */
    public function closingBalance(array $scope, string $asOfDate, AccountNature $nature, bool $includeDrafts = false): float
    {
        $totals = $this->scopedQuery($scope, $includeDrafts)
            ->where('journal_entries.date', '<=', $asOfDate)
            ->selectRaw('SUM(journal_entry_details.debit) as total_debit, SUM(journal_entry_details.credit) as total_credit')
            ->first();

        return $this->signedBalance((float) ($totals->total_debit ?? 0), (float) ($totals->total_credit ?? 0), $nature);
    }

    /**
     * بناء الرصيد الافتتاحي والحركات والملخص لنطاق محدد
     */
    protected function buildStatement(
        array $scope,
        string $fromDate,
        string $toDate,
        AccountNature $nature,
        bool $includeDrafts,
        bool $withAccountColumn
    ): array {
        // 2. حساب الرصيد الافتتاحي (قبل تاريخ البداية)
        $openingBalance = $this->calculateOpeningBalance($scope, $fromDate, $nature, $includeDrafts);

        // 3. جلب حركات الفترة المحددة
        $transactions = $this->fetchPeriodTransactions($scope, $fromDate, $toDate, $includeDrafts, $withAccountColumn);

        // 4. معالجة الرصيد التراكمي (Running Balance) وتجهيز المخرجات
        $processedTransactions = [];
        $runningBalance = $openingBalance;
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($transactions as $tx) {
            $debit = (float) $tx->debit;
            $credit = (float) $tx->credit;

            $totalDebit += $debit;
            $totalCredit += $credit;

            // معادلة الرصيد بناءً على طبيعة الحساب
            if ($nature === AccountNature::Debit) {
                $runningBalance += ($debit - $credit);
            } else {
                $runningBalance += ($credit - $debit);
            }

            $row = [
                'id'               => $tx->journal_entry_id,
                'source_id'        => $tx->entry->source_id,
                'date'             => $tx->entry->date->format('Y-m-d'),
                'entry_number'     => $tx->entry->entry_number
                  ?? ($tx->entry->status === EntryStatus::Posted
                      ? 'POSTED-#' . $tx->entry->id
                      : 'DRAFT-#' . $tx->entry->id),
                'status'           => $tx->entry->status->value,
                'source'           => $tx->entry->source->value,
                'description'      => $tx->description ?? $tx->entry->description,
                'opposite_account' => $this->getOppositeAccountName($tx->journal_entry_id, $tx->id),
                'debit'            => $debit,
                'credit'           => $credit,
                'balance'          => $runningBalance,
            ];

            if ($withAccountColumn) {
                $row['account_code'] = $tx->account?->code;
                $row['account_name'] = $tx->account?->name;
            }

            $processedTransactions[] = $row;
        }

        // 5. إرجاع التقرير جاهزاً للـ Resource أو الـ Vue
        return [
            'summary' => [
                'opening_balance' => $openingBalance,
                'total_debit'     => $totalDebit,
                'total_credit'    => $totalCredit,
                'closing_balance' => $runningBalance,
            ],
            'transactions' => $processedTransactions
        ];
    }

    /**
     * الاستعلام الأساسي الموحد لنطاق الكشف:
     * account_ids (إلزامي)، cost_center_id، party_type + party_id، unassigned_only (السطور بلا طرف)
     */
    protected function scopedQuery(array $scope, bool $includeDrafts): Builder
    {
        $statuses = $includeDrafts
            ? [EntryStatus::Posted->value, EntryStatus::Draft->value]
            : [EntryStatus::Posted->value];

        $partyType = $scope['party_type'] ?? null;
        $partyId = $scope['party_id'] ?? null;
        $costCenterId = $scope['cost_center_id'] ?? null;

        return JournalEntryDetail::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_entry_id')
            ->whereNull('journal_entries.deleted_at')
            ->whereIn('journal_entries.status', $statuses)
            ->whereIn('journal_entry_details.account_id', $scope['account_ids'])
            ->when($costCenterId, fn ($q) => $q->where('journal_entry_details.cost_center_id', $costCenterId))
            ->when($partyType && $partyId, fn ($q) => $q->where('journal_entry_details.party_type', $partyType)
                                                       ->where('journal_entry_details.party_id', $partyId))
            ->when(!empty($scope['unassigned_only']), fn ($q) => $q->whereNull('journal_entry_details.party_type'));
    }

    /**
     * استعلام الرصيد الافتتاحي (سريع جداً باستخدام SUM في قاعدة البيانات مباشرة)
     */
    protected function calculateOpeningBalance(array $scope, string $fromDate, AccountNature $nature, bool $includeDrafts): float
    {
        $totals = $this->scopedQuery($scope, $includeDrafts)
            ->where('journal_entries.date', '<', $fromDate)
            ->selectRaw('SUM(journal_entry_details.debit) as total_debit, SUM(journal_entry_details.credit) as total_credit')
            ->first();

        return $this->signedBalance((float) ($totals->total_debit ?? 0), (float) ($totals->total_credit ?? 0), $nature);
    }

    /**
     * استعلام جلب تفاصيل حركات الفترة بشكل مرتب
     */
    protected function fetchPeriodTransactions(array $scope, string $fromDate, string $toDate, bool $includeDrafts, bool $withAccount)
    {
        return $this->scopedQuery($scope, $includeDrafts)
            ->select('journal_entry_details.*') // لضمان عدم تداخل أعمدة الـ Join
            ->whereBetween('journal_entries.date', [$fromDate, $toDate])
            ->with($withAccount ? ['entry', 'account:id,code,name'] : ['entry'])
            ->orderBy('journal_entries.date', 'asc')
            ->orderBy('journal_entries.id', 'asc') // ترتيب إضافي في حال وجود قيدين في نفس اليوم
            ->get();
    }

    protected function signedBalance(float $debit, float $credit, AccountNature $nature): float
    {
        return round($nature === AccountNature::Debit ? ($debit - $credit) : ($credit - $debit), 4);
    }

    /**
     * دالة مساعدة ذكية لاستخراج "الحساب المقابل"
     */
    protected function getOppositeAccountName(int $entryId, int $currentDetailId): string
    {
        // نجلب الأسطر الأخرى في نفس القيد
        $otherDetails = JournalEntryDetail::with('account')
            ->where('journal_entry_id', $entryId)
            ->where('id', '!=', $currentDetailId)
            ->get();

        if ($otherDetails->count() === 1) {
            // إذا كان هناك سطر واحد مقابل، نعيد اسمه
            return $otherDetails->first()->account->name;
        }

        // إذا كان القيد مركب (يحتوي على عدة حسابات مقابلة)
        return 'مذكورين (قيد مركب)';
    }
}
