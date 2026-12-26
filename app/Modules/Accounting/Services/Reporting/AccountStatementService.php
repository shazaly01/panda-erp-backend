<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalEntryDetail;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\HR\Models\PayrollBatch;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Purchasing\Models\PurchaseReturn;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AccountStatementService
{
    /**
     * المستندات المرتبطة بالقيود عبر reference_type / reference_id: الفئة => [نوع المستند، عمود الرقم]
     */
    protected const REFERENCE_DOCUMENTS = [
        SalesInvoice::class   => ['sales_invoice', 'invoice_number'],
        SalesReturn::class    => ['sales_return', 'return_number'],
        PurchaseBill::class   => ['purchase_bill', 'bill_number'],
        PurchaseReturn::class => ['purchase_return', 'return_number'],
        PayrollBatch::class   => ['payroll_batch', 'number'],
    ];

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
        bool $includeDrafts = false, // [جديد] خيار تضمين المسودات
        bool $withoutCostCenter = false
    ): array {
        // 1. جلب معلومات الحساب لمعرفة طبيعته
        $account = Account::findOrFail($accountId);
        $nature = $account->nature;

        $scope = [
            'account_ids'         => [$accountId],
            'cost_center_id'      => $costCenterId,
            'without_cost_center' => $withoutCostCenter,
            'party_type'          => $partyType,
            'party_id'            => $partyId,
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
        bool $includeDrafts = false,
        bool $withoutCostCenter = false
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

        // أدوار بطبيعة واحدة تُعرض بطبيعتها، والمختلطة (عميل ومورد) بصافي مدين
        $natures = array_unique(array_map(fn (SubledgerType $role): string => $role->nature()->value, $roles));
        $nature = count($natures) === 1 ? $roles[0]->nature() : AccountNature::Debit;
        $display = PartyRegistry::describe($party);

        $report = $this->buildStatement([
            'account_ids'         => $accountIds,
            'cost_center_id'      => $costCenterId,
            'without_cost_center' => $withoutCostCenter,
            'party_type'          => $partyClass,
            'party_id'            => $partyId,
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

        // المستند المصدري لكل قيد (فاتورة، سند، مرتجع، مسير...) لفتحه من الكشف
        $documents = $this->resolveDocuments($transactions);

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

            $entryNumber = $tx->entry->entry_number
                ?? ($tx->entry->status === EntryStatus::Posted
                    ? 'POSTED-#' . $tx->entry->id
                    : 'DRAFT-#' . $tx->entry->id);

            $row = [
                'id'               => $tx->journal_entry_id,
                'source_id'        => $tx->entry->source_id,
                'date'             => $tx->entry->date->format('Y-m-d'),
                'entry_number'     => $entryNumber,
                'status'           => $tx->entry->status->value,
                'source'           => $tx->entry->source->value,
                // عند غياب مستند مصدري (قيد يدوي، افتتاحي، أو مستند محذوف) يكون المستند هو القيد نفسه
                'document'         => $documents[$tx->journal_entry_id] ?? [
                    'type'   => 'journal_entry',
                    'id'     => $tx->journal_entry_id,
                    'number' => (string) $entryNumber,
                ],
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
     * account_ids (إلزامي)، cost_center_id (المركز وكل ما تحته، مطابقاً لقائمة الدخل)،
     * without_cost_center (السطور بلا مركز فقط)، party_type + party_id، unassigned_only (السطور بلا طرف)
     */
    protected function scopedQuery(array $scope, bool $includeDrafts): Builder
    {
        $statuses = $includeDrafts
            ? [EntryStatus::Posted->value, EntryStatus::Draft->value]
            : [EntryStatus::Posted->value];

        $partyType = $scope['party_type'] ?? null;
        $partyId = $scope['party_id'] ?? null;
        $withoutCostCenter = !empty($scope['without_cost_center']);
        $costCenterId = $withoutCostCenter ? null : ($scope['cost_center_id'] ?? null);

        return JournalEntryDetail::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_entry_id')
            ->whereNull('journal_entries.deleted_at')
            ->whereIn('journal_entries.status', $statuses)
            ->whereIn('journal_entry_details.account_id', $scope['account_ids'])
            ->when($withoutCostCenter, fn ($q) => $q->whereNull('journal_entry_details.cost_center_id'))
            ->when($costCenterId, fn ($q) => $q->whereIn('journal_entry_details.cost_center_id', CostCenter::subtreeIds((int) $costCenterId)))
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

    /**
     * تحديد المستند المصدري لكل قيد في الحركات بأرقامه، باستعلام واحد لكل نوع مستند (بدون N+1)
     *
     * @return array<int, array{type: string, id: int, number: string}> مفهرسة بمعرّف القيد
     */
    protected function resolveDocuments(Collection $transactions): array
    {
        $keys = [];
        $idsByClass = [];

        foreach ($transactions as $tx) {
            $entry = $tx->entry;
            if (!$entry || isset($keys[$entry->id])) {
                continue;
            }

            $key = $this->documentKey($entry);
            if ($key === null) {
                continue;
            }

            $keys[$entry->id] = $key;
            $idsByClass[$key['class']]['column'] = $key['column'];
            $idsByClass[$key['class']]['ids'][] = $key['id'];
        }

        $numbers = [];
        foreach ($idsByClass as $class => $group) {
            $numbers[$class] = $class::query()
                ->whereIn('id', array_unique($group['ids']))
                ->pluck($group['column'], 'id')
                ->all();
        }

        $documents = [];
        foreach ($keys as $entryId => $key) {
            $number = $numbers[$key['class']][$key['id']] ?? null;

            // المستند غير موجود (محذوف): يُترك ليُعرض القيد نفسه
            if ($number === null) {
                continue;
            }

            $documents[$entryId] = [
                'type'   => $key['type'],
                'id'     => $key['id'],
                'number' => (string) $number,
            ];
        }

        return $documents;
    }

    /**
     * مفتاح المستند المصدري للقيد: السندات عبر source_id، وبقية المستندات عبر reference_type / reference_id
     *
     * @return array{class: class-string, id: int, type: string, column: string}|null
     */
    protected function documentKey(JournalEntry $entry): ?array
    {
        if (in_array($entry->source, [EntrySource::Payment, EntrySource::Receipt], true) && $entry->source_id) {
            return [
                'class'  => Voucher::class,
                'id'     => (int) $entry->source_id,
                'type'   => $entry->source === EntrySource::Payment ? 'payment_voucher' : 'receipt_voucher',
                'column' => 'number',
            ];
        }

        if ($entry->reference_id && isset(self::REFERENCE_DOCUMENTS[$entry->reference_type])) {
            [$type, $column] = self::REFERENCE_DOCUMENTS[$entry->reference_type];

            return [
                'class'  => $entry->reference_type,
                'id'     => (int) $entry->reference_id,
                'type'   => $type,
                'column' => $column,
            ];
        }

        return null;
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
