<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Contracts\VoucherSettleable;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalEntryDetail;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherDetail;
use App\Modules\Core\Models\Partner;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\PayrollBatch;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Models\PayslipSettlement;
use App\Modules\Purchasing\Enums\BillStatus;
use App\Modules\Purchasing\Models\PurchaseBill;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class VoucherService
{
    public function __construct(
        protected SequenceService $sequenceService,
        protected CostCenterRequirementService $costCenterRequirement
    ) {}

    /**
     * إنشاء سند جديد (مسودة)
     */
    public function createVoucher(array $data): Voucher
    {
        return DB::transaction(function () use ($data): Voucher {
            $typeValue = strtolower((string) ($data['type'] instanceof VoucherType ? $data['type']->value : $data['type']));

            // التحقق من كفاية رصيد الخزينة أو البنك في حال كان السند سند صرف
            if ($typeValue === 'payment') {
                $this->ensureSufficientBalance(
                    isset($data['box_id']) ? (int) $data['box_id'] : null,
                    isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
                    (float) $data['amount']
                );
            }

            // 1. تجهيز بيانات الترقيم (الفرع اختياري)
            $branch = ! empty($data['branch_id'])
                ? CostCenter::find($data['branch_id'])
                : null;
            $prefix = $branch?->code_prefix;

            // تحديد كود الترقيم بحسب نوع السند (PAYMENT أو RECEIPT)
            $documentCode = $typeValue === 'payment'
                ? 'acc_payment'
                : 'acc_receipt';

            // 2. توليد الرقم التسلسلي بالاعتماد على تاريخ السند المدخل
            $number = $this->sequenceService->generateNumber(
                $documentCode,
                null,
                $prefix,
                (string) $data['date']
            );

            // 3. إنشاء رأس السند
            $voucher = Voucher::create([
                'branch_id'       => $data['branch_id'] ?? null,
                'type'            => $data['type'],
                'number'          => $number,
                'paper_ref'       => $data['paper_ref'] ?? null,
                'bank_ref_number' => $data['bank_ref_number'] ?? null,
                'date'            => $data['date'],
                'payee_name'      => $data['payee_name'],
                'description'     => $data['description'] ?? null,
                'box_id'          => $data['box_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'currency_id'     => $data['currency_id'],
                'exchange_rate'   => $data['exchange_rate'] ?? 1.0,
                'amount'          => $data['amount'],
                'status'          => VoucherStatus::Draft,
                'created_by'      => Auth::id(),
            ]);

            // 4. إنشاء التفاصيل (السطور) مع بيانات الطرف والمستند المرجعي
            foreach ($data['details'] as $detail) {
                $voucher->details()->create([
                    'account_id'     => $detail['account_id'],
                    'cost_center_id' => $detail['cost_center_id'] ?? null,
                    'amount'         => $detail['amount'],
                    'description'    => $detail['description'] ?? null,
                    'party_type'     => $detail['party_type'] ?? null,
                    'party_id'       => isset($detail['party_id']) ? (string) $detail['party_id'] : null,
                    'reference_type' => $detail['reference_type'] ?? null,
                    'reference_id'   => isset($detail['reference_id']) ? (int) $detail['reference_id'] : null,
                ]);
            }

            return $voucher;
        });
    }

    /**
     * تحديث السند (مسودة أو مُرحّل) مع الحفاظ على نفس رقم السند ورقم القيد المرتبط
     */
    public function updateVoucher(Voucher $voucher, array $data): Voucher
    {
        if ($voucher->status === VoucherStatus::Void) {
            throw new Exception('لا يمكن تعديل سند ملغي.');
        }

        return DB::transaction(function () use ($voucher, $data): Voucher {
            $wasPosted = $voucher->isPosted();
            $oldBoxId = $voucher->box_id ? (int) $voucher->box_id : null;
            $oldBankId = $voucher->bank_account_id ? (int) $voucher->bank_account_id : null;
            $oldAmount = (float) $voucher->amount;

            $newBoxId = isset($data['box_id']) && $data['box_id'] ? (int) $data['box_id'] : null;
            $newBankId = isset($data['bank_account_id']) && $data['bank_account_id'] ? (int) $data['bank_account_id'] : null;

            // التحقق من كفاية الرصيد في حال كان السند سند صرف
            if ($voucher->type === VoucherType::Payment) {
                $previousDeductedAmount = 0.0;

                // إذا كان السند مرحلاً مسبقاً وعلى نفس الخزينة أو البنك، نضيف مبلغه السابق للرصيد المتاح
                if ($wasPosted) {
                    if ($newBoxId !== null && $newBoxId === $oldBoxId) {
                        $previousDeductedAmount = $oldAmount;
                    } elseif ($newBankId !== null && $newBankId === $oldBankId) {
                        $previousDeductedAmount = $oldAmount;
                    }
                }

                $this->ensureSufficientBalance(
                    $newBoxId,
                    $newBankId,
                    (float) $data['amount'],
                    $previousDeductedAmount
                );
            }

            // المستندات المسددة بالسطور الحالية تُعاد تسويتها بعد الحفظ حتى لو أزيلت من السند
            $settleables = $wasPosted ? $this->settleableDocuments($voucher) : [];

            // عكس تسوية الفواتير المرجعية القديمة قبل استبدال السطور إذا كان السند مرحلاً
            if ($wasPosted) {
                $this->reverseReferencedDocuments($voucher);
            }

            // تحديث رأس السند مع الحفاظ على نفس الرقم والحالة
            $voucher->update([
                'branch_id'       => array_key_exists('branch_id', $data) ? $data['branch_id'] : $voucher->branch_id,
                'date'            => $data['date'],
                'paper_ref'       => array_key_exists('paper_ref', $data) ? $data['paper_ref'] : $voucher->paper_ref,
                'bank_ref_number' => array_key_exists('bank_ref_number', $data) ? $data['bank_ref_number'] : $voucher->bank_ref_number,
                'payee_name'      => array_key_exists('payee_name', $data) ? $data['payee_name'] : $voucher->payee_name,
                'description'     => array_key_exists('description', $data) ? $data['description'] : $voucher->description,
                'box_id'          => $newBoxId,
                'bank_account_id' => $newBankId,
                'currency_id'     => $data['currency_id'],
                'exchange_rate'   => $data['exchange_rate'] ?? 1.0,
                'amount'          => $data['amount'],
            ]);

            // حذف التفاصيل السابقة وإعادة إنشائها بالحقول المحدثة
            $voucher->details()->delete();

            foreach ($data['details'] as $detail) {
                $voucher->details()->create([
                    'account_id'     => $detail['account_id'],
                    'cost_center_id' => $detail['cost_center_id'] ?? null,
                    'amount'         => $detail['amount'],
                    'description'    => $detail['description'] ?? null,
                    'party_type'     => $detail['party_type'] ?? null,
                    'party_id'       => isset($detail['party_id']) ? (string) $detail['party_id'] : null,
                    'reference_type' => $detail['reference_type'] ?? null,
                    'reference_id'   => isset($detail['reference_id']) ? (int) $detail['reference_id'] : null,
                ]);
            }

            $voucher->refresh();
            $voucher->load('details');

            // إذا كان السند مرحلاً، نحدث القيد المحاسبي المرتبط مباشرة بنفس الرقم ونعيد تسوية الفواتير
            if ($wasPosted) {
                $this->syncPostedJournalEntry($voucher);
                $this->settleReferencedDocuments($voucher);
                $this->refreshSettleables($settleables + $this->settleableDocuments($voucher));
            }

            return $voucher->refresh();
        });
    }

    /**
     * ترحيل السند وتحويله لقيد محاسبي وتسوية الفواتير المرجعية
     */
    public function postVoucher(Voucher $voucher): Voucher
    {
        if ($voucher->isPosted()) {
            throw new Exception('هذا السند مرحل مسبقاً.');
        }

        return DB::transaction(function () use ($voucher): Voucher {
            // التحقق النهائي من كفاية الرصيد قبل الترحيل الفعلي في دفتر الأستاذ
            if ($voucher->type === VoucherType::Payment) {
                $this->ensureSufficientBalance(
                    $voucher->box_id ? (int) $voucher->box_id : null,
                    $voucher->bank_account_id ? (int) $voucher->bank_account_id : null,
                    (float) $voucher->amount
                );
            }

            $voucher->loadMissing('details');

            // إنشاء القيد المحاسبي المرتبط بالسند
            $this->createJournalEntryForVoucher($voucher);

            // تسوية الفواتير المرجعية وتحديث مبالغ السداد وحالاتها
            $this->settleReferencedDocuments($voucher);

            // تحديث حالة السند
            $voucher->update([
                'status'    => VoucherStatus::Posted,
                'posted_by' => Auth::id(),
                'posted_at' => Carbon::now(),
            ]);

            $this->refreshSettleables($this->settleableDocuments($voucher));

            return $voucher->refresh();
        });
    }

    /**
     * إلغاء ترحيل السند وحذف القيد المحاسبي المرتبط وإعادته لمسودة
     */
    public function unpostVoucher(Voucher $voucher): Voucher
    {
        if (! $voucher->isPosted()) {
            throw new Exception('لا يمكن إلغاء الترحيل لأن السند ليس في حالة ترحيل.');
        }

        return DB::transaction(function () use ($voucher): Voucher {
            // عكس تسوية الفواتير المرجعية
            $this->reverseReferencedDocuments($voucher);

            // حذف القيود اليومية المرتبطة بهذا السند نهائياً
            $this->deleteLinkedJournalEntries($voucher);

            // إعادة حالة السند إلى مسودة وتصفير بيانات الترحيل
            $voucher->update([
                'status'    => VoucherStatus::Draft,
                'posted_by' => null,
                'posted_at' => null,
            ]);

            $this->refreshSettleables($this->settleableDocuments($voucher));

            return $voucher->refresh();
        });
    }

    /**
     * حذف السند (مسودة أو مُرحّل حسب الصلاحية) مع حذف قيده المحاسبي وعكس التسويات
     */
    public function deleteVoucher(Voucher $voucher): void
    {
        DB::transaction(function () use ($voucher): void {
            $settleables = $voucher->isPosted() ? $this->settleableDocuments($voucher) : [];

            if ($voucher->isPosted()) {
                $this->reverseReferencedDocuments($voucher);
                $this->deleteLinkedJournalEntries($voucher);
            }

            $voucher->details()->delete();
            $voucher->delete();

            $this->refreshSettleables($settleables);
        });
    }

    /**
     * إنشاء قيد يومية جديد للسند عند الترحيل
     */
    protected function createJournalEntryForVoucher(Voucher $voucher): JournalEntry
    {
        $entryNumber = $this->sequenceService->generateNumber(
            'acc_journal_entry',
            null,
            null,
            (string) $voucher->date
        );

        $journalEntry = JournalEntry::create([
            'entry_number' => $entryNumber,
            'date'         => $voucher->date,
            'description'  => "سند {$voucher->type->label()} رقم {$voucher->number} - {$voucher->description}",
            'currency_id'  => $voucher->currency_id,
            'status'       => EntryStatus::Posted,
            'source'       => $voucher->type->value,
            'source_id'    => $voucher->id,
            'posted_at'    => Carbon::now(),
            'created_by'   => Auth::id(),
        ]);

        $this->createJournalEntryLines($journalEntry, $voucher);

        return $journalEntry;
    }

    /**
     * تحديث القيد اليومي المرتبط بسند مرحّل مع الحفاظ على نفس رقم القيد
     */
    protected function syncPostedJournalEntry(Voucher $voucher): void
    {
        $journalEntry = $this->findLinkedJournalEntries($voucher)->first();

        if (! $journalEntry) {
            $this->createJournalEntryForVoucher($voucher);
            return;
        }

        // تحديث بيانات رأس القيد فقط مع الإبقاء على نفس entry_number و id
        $journalEntry->update([
            'date'        => $voucher->date,
            'description' => "سند {$voucher->type->label()} رقم {$voucher->number} - {$voucher->description}",
            'currency_id' => $voucher->currency_id,
            'source_id'   => $voucher->id,
        ]);

        // حذف التفاصيل القديمة وإعادة بنائها
        $journalEntry->details()->delete();
        $this->createJournalEntryLines($journalEntry, $voucher);
    }

    /**
     * بناء أسطر المدين والدائن للقيد المحاسبي من بيانات السند
     */
    protected function createJournalEntryLines(JournalEntry $journalEntry, Voucher $voucher): void
    {
        $mainAccount = null;
        $partyType = null;
        $partyId = null;

        if ($voucher->box_id) {
            $box = Box::findOrFail($voucher->box_id);
            $mainAccount = $box->account_id;
            $partyType = Box::class;
            $partyId = $box->id;
        } elseif ($voucher->bank_account_id) {
            $bank = BankAccount::findOrFail($voucher->bank_account_id);
            $mainAccount = $bank->account_id;
            $partyType = BankAccount::class;
            $partyId = $bank->id;
        }

        if (! $mainAccount) {
            throw new Exception('لا يوجد حساب مالي مرتبط بالخزينة أو البنك المختار.');
        }

        $isPayment = ($voucher->type === VoucherType::Payment);

        // أ) الطرف الرئيسي (الخزينة أو البنك)
        JournalEntryDetail::create([
            'journal_entry_id' => $journalEntry->id,
            'account_id'       => $mainAccount,
            'debit'            => $isPayment ? 0.0 : $voucher->amount,
            'credit'           => $isPayment ? $voucher->amount : 0.0,
            'cost_center_id'   => $voucher->branch_id,
            'description'      => $voucher->description,
            'party_type'       => $partyType,
            'party_id'         => $partyId ? (string) $partyId : null,
        ]);

        // ب) الأطراف التفصيلية (الموردين / العملاء / المصروفات)
        // السطر بلا مركز تكلفة يأخذ فرع السند، فمصروف يُصرف من فرع يُحمَّل عليه ما لم يُحدَّد غيره
        foreach ($voucher->details as $detail) {
            JournalEntryDetail::create([
                'journal_entry_id' => $journalEntry->id,
                'account_id'       => $detail->account_id,
                'debit'            => $isPayment ? $detail->amount : 0.0,
                'credit'           => $isPayment ? 0.0 : $detail->amount,
                'cost_center_id'   => $detail->cost_center_id ?? $voucher->branch_id,
                'description'      => $detail->description ?? $voucher->description,
                'party_type'       => $detail->party_type,
                'party_id'         => $detail->party_id ? (string) $detail->party_id : null,
            ]);
        }

        // مراكز التكلفة الإلزامية على الحسابات المُعلَّمة (التنفيذ داخل معاملة الترحيل فيُلغى عند الرفض)
        $this->costCenterRequirement->assertLines($journalEntry->details()->get());
    }

    /**
     * جلب القيود اليومية المرتبطة بالسند (بما فيها القيود القديمة التي لم يُحفظ فيها source_id)
     */
    protected function findLinkedJournalEntries(Voucher $voucher)
    {
        $entries = JournalEntry::where('source', $voucher->type->value)
            ->where('source_id', $voucher->id)
            ->get();

        if ($entries->isEmpty() && $voucher->number) {
            $entries = JournalEntry::where('source', $voucher->type->value)
                ->whereNull('source_id')
                ->where('description', 'like', "%رقم {$voucher->number} -%")
                ->get();
        }

        return $entries;
    }

    /**
     * حذف القيود اليومية المرتبطة بالسند نهائياً
     */
    protected function deleteLinkedJournalEntries(Voucher $voucher): void
    {
        $journalEntries = $this->findLinkedJournalEntries($voucher);

        foreach ($journalEntries as $entry) {
            $entry->update(['status' => EntryStatus::Draft]);
            $entry->details()->delete();
            $entry->forceDelete();
        }
    }

    /**
     * التحقق من كفاية رصيد الخزينة أو الحساب البنكي قبل الصرف
     */
    protected function ensureSufficientBalance(
        ?int $boxId,
        ?int $bankAccountId,
        float $amount,
        float $creditBackAmount = 0.0
    ): void {
        $accountId = null;
        $sourceLabel = '';

        if ($boxId) {
            $box = Box::findOrFail($boxId);
            $accountId = $box->account_id;
            $sourceLabel = "الخزينة ({$box->name})";
        } elseif ($bankAccountId) {
            $bank = BankAccount::findOrFail($bankAccountId);
            $accountId = $bank->account_id;
            $sourceLabel = "الحساب البنكي ({$bank->bank_name} - {$bank->account_number})";
        }

        if (! $accountId) {
            throw new Exception('لا يوجد حساب مالي مرتبط بالخزينة أو البنك المختار.');
        }

        // قفل سجل الحساب أثناء العملية لمنع التضارب المتزامن في الصرف
        $account = Account::whereKey($accountId)->lockForUpdate()->firstOrFail();
        $availableBalance = round($account->getCurrentBalance() + $creditBackAmount, 4);

        if ($amount > ($availableBalance + 0.0001)) {
            $formattedBalance = number_format($availableBalance, 2);
            $formattedAmount = number_format($amount, 2);
            throw new Exception("رصيد {$sourceLabel} غير كافٍ لإتمام عملية الصرف. الرصيد المتاح: {$formattedBalance}، والمبلغ المطلوب صرفه: {$formattedAmount}.");
        }
    }

    /**
     * تسوية المستندات والفواتير وقسائم الرواتب المفتوحة المرتبطة بسطور السند
     */
    protected function settleReferencedDocuments(Voucher $voucher): void
    {
        $voucher->loadMissing('details.reference');

        $isPayment = ($voucher->type === VoucherType::Payment);
        $salariesPayableAccountId = null;
        $hasEmployeeLines = $isPayment && $voucher->details->contains(
            fn (VoucherDetail $detail): bool => $this->isEmployeeParty($detail->party_type) && ! empty($detail->party_id)
        );

        if ($hasEmployeeLines) {
            $salariesPayableAccountId = $this->resolveSalariesPayableAccountId(
                $voucher->branch_id ? (int) $voucher->branch_id : null
            );
        }

        // تخصيصات سند القبض على فواتير المبيعات: تُجمع لكل فاتورة ثم يُعاد احتساب حالتها من المصدر الموحد
        $salesAllocations = [];

        foreach ($voucher->details as $detail) {
            if ($detail->reference_type && $detail->reference_id) {
                $reference = $detail->reference;

                if (! $isPayment && $reference instanceof SalesInvoice) {
                    if ((string) $detail->party_type !== Partner::class || (int) $detail->party_id !== (int) $reference->partner_id) {
                        throw new Exception("لا يمكن تخصيص السداد على الفاتورة ({$reference->invoice_number}) لأنها لا تخص العميل المحدد في سطر السند.");
                    }

                    $salesAllocations[$reference->id] = [
                        'invoice' => $reference,
                        'amount'  => round(($salesAllocations[$reference->id]['amount'] ?? 0.0) + (float) $detail->amount, 2),
                    ];
                } elseif ($reference instanceof PurchaseBill) {
                    $settledAmount = (float) $detail->amount;
                    $newPaidAmount = round((float) $reference->paid_amount + $settledAmount, 4);
                    $newRemainingAmount = max(0.0, round((float) $reference->total_amount - $newPaidAmount, 4));

                    $newStatus = $newRemainingAmount <= 0.0001
                        ? BillStatus::PAID
                        : BillStatus::PARTIALLY_PAID;

                    $reference->update([
                        'paid_amount'      => $newPaidAmount,
                        'remaining_amount' => $newRemainingAmount,
                        'status'           => $newStatus,
                        'updated_by'       => Auth::id() ?? $voucher->created_by,
                    ]);
                } elseif ($isPayment && $reference instanceof Loan && $reference->status === 'approved') {
                    $reference->update([
                        'status'     => 'paid_to_employee',
                        'voucher_id' => $voucher->id,
                    ]);
                }
            }

            // تسوية قسائم الرواتب المفتوحة للموظف (FIFO) عند ترحيل سند صرف على حساب الرواتب المستحقة (21301)
            if (
                $isPayment
                && $salariesPayableAccountId !== null
                && (int) $detail->account_id === $salariesPayableAccountId
                && $this->isEmployeeParty($detail->party_type)
                && ! empty($detail->party_id)
            ) {
                $this->settleEmployeePayslipsFromVoucher(
                    $voucher,
                    $detail,
                    (int) $detail->party_id,
                    (float) $detail->amount
                );
            }
        }

        foreach ($salesAllocations as ['invoice' => $invoice, 'amount' => $amount]) {
            /** @var SalesInvoice $lockedInvoice */
            $lockedInvoice = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $openAmount = round((float) $lockedInvoice->total_amount - $lockedInvoice->settledAmount($voucher->id), 2);

            if ($amount > $openAmount + 0.009) {
                throw new Exception(
                    "مبلغ التخصيص على الفاتورة ({$lockedInvoice->invoice_number}) يتجاوز المتبقي عليها. المتبقي: "
                    . number_format(max(0.0, $openAmount), 2) . '، والمخصص: ' . number_format($amount, 2)
                    . '. سجّل الزيادة كسطر على الحساب بدون فاتورة.'
                );
            }

            $lockedInvoice->refreshSettlement($voucher->id, $amount);
        }
    }

    /**
     * عكس تسوية المستندات والفواتير وقسائم الرواتب المرتبطة بسطور السند عند إلغاء الترحيل أو التعديل أو الحذف
     */
    protected function reverseReferencedDocuments(Voucher $voucher): void
    {
        $voucher->loadMissing('details.reference');

        foreach ($voucher->details as $detail) {
            if (! $detail->reference_type || ! $detail->reference_id) {
                continue;
            }

            $reference = $detail->reference;

            if ($reference instanceof SalesInvoice) {
                // إعادة الاحتساب من المصدر الموحد مع استبعاد هذا السند (ما زال مرحّلاً لحظة العكس)
                SalesInvoice::whereKey($reference->id)->lockForUpdate()->firstOrFail()->refreshSettlement($voucher->id);
            } elseif ($reference instanceof PurchaseBill) {
                $reversedAmount = (float) $detail->amount;
                $newPaidAmount = max(0.0, round((float) $reference->paid_amount - $reversedAmount, 4));
                $newRemainingAmount = max(0.0, round((float) $reference->total_amount - $newPaidAmount, 4));

                $updatePayload = [
                    'paid_amount'      => $newPaidAmount,
                    'remaining_amount' => $newRemainingAmount,
                    'updated_by'       => Auth::id() ?? $voucher->created_by,
                ];

                if ($newRemainingAmount <= 0.0001) {
                    $updatePayload['status'] = BillStatus::PAID;
                } elseif ($newPaidAmount > 0.0001) {
                    $updatePayload['status'] = BillStatus::PARTIALLY_PAID;
                }

                $reference->update($updatePayload);
            }
        }

        // حماية وعكس ربط سلف الموظفين المرتبطة بسند الصرف
        $linkedLoans = Loan::with('employee:id,full_name')
            ->where('voucher_id', $voucher->id)
            ->lockForUpdate()
            ->get();

        foreach ($linkedLoans as $linkedLoan) {
            $hasDeductedInstallments = $linkedLoan->installments()
                ->where('status', 'deducted')
                ->exists();

            if ($hasDeductedInstallments) {
                $empName = $linkedLoan->employee?->full_name ?? "#{$linkedLoan->employee_id}";
                throw new Exception(
                    "لا يمكن إلغاء ترحيل أو تعديل سند الصرف ({$voucher->number}) لأنه مرتبط بسلفة الموظف ({$empName}) وقد تم خصم قسط واحد أو أكثر منها في مسيرات الرواتب."
                );
            }

            if ($linkedLoan->status === 'paid_to_employee') {
                $linkedLoan->update([
                    'status'     => 'approved',
                    'voucher_id' => null,
                ]);
            }
        }

        // عكس أي تسويات نفذها هذا السند على قسائم الرواتب المفتوحة واستعادة أرصدتها المتبقية
        $payslipSettlements = PayslipSettlement::where('voucher_id', $voucher->id)
            ->lockForUpdate()
            ->get();

        foreach ($payslipSettlements as $settlement) {
            $targetPayslip = Payslip::whereKey($settlement->target_payslip_id)
                ->lockForUpdate()
                ->first();

            if ($targetPayslip) {
                $targetPayslip->update([
                    'remaining_amount' => round((float) $targetPayslip->remaining_amount + (float) $settlement->amount, 2),
                ]);
            }

            $settlement->forceDelete();
        }
    }

    /**
     * المستندات المشار إليها في سطور السند التي تعيد احتساب المسدد منها بنفسها (مثل اشتراكات الأسهم)
     *
     * @return array<string, VoucherSettleable>
     */
    protected function settleableDocuments(Voucher $voucher): array
    {
        $voucher->loadMissing('details.reference');

        $documents = [];
        foreach ($voucher->details as $detail) {
            if ($detail->reference_type && $detail->reference_id && $detail->reference instanceof VoucherSettleable) {
                $documents["{$detail->reference_type}#{$detail->reference_id}"] = $detail->reference;
            }
        }

        return $documents;
    }

    /**
     * @param array<string, VoucherSettleable> $documents
     */
    protected function refreshSettleables(array $documents): void
    {
        foreach ($documents as $document) {
            $document->refreshVoucherSettlement();
        }
    }

    /**
     * التحقق مما إذا كان الطرف يمثل موظفاً (يدعم الصيغتين الكاملة والقديمة)
     */
    protected function isEmployeeParty(?string $partyType): bool
    {
        return $partyType === Employee::class;
    }

    /**
     * جلب معرف حساب الرواتب المستحقة (hr_salaries_payable) بأمان دون تعطيل السندات غير المرتبطة بالموارد البشرية
     */
    protected function resolveSalariesPayableAccountId(?int $branchId): ?int
    {
        $accountId = AccountMapping::query()
            ->where('key', 'hr_salaries_payable')
            ->where(function ($query) use ($branchId): void {
                if ($branchId !== null) {
                    $query->where('branch_id', $branchId)
                        ->orWhereNull('branch_id');
                } else {
                    $query->whereNull('branch_id');
                }
            })
            ->orderByDesc('branch_id')
            ->value('account_id');

        return $accountId !== null ? (int) $accountId : null;
    }

    /**
     * تصفية قسائم الرواتب المفتوحة للموظف من سند صرف محاسبي (أولوية للمرجع المحدد إن وجد ثم FIFO للأقدم)
     */
    protected function settleEmployeePayslipsFromVoucher(
        Voucher $voucher,
        VoucherDetail $detail,
        int $employeeId,
        float $amount
    ): void {
        $remainingToApply = round($amount, 2);
        if ($remainingToApply <= 0.0) {
            return;
        }

        $candidatePayslips = collect();

        if ($detail->reference_type === Payslip::class && $detail->reference_id) {
            $referencedPayslips = Payslip::where('payslips.id', (int) $detail->reference_id)
                ->where('payslips.employee_id', $employeeId)
                ->where('payslips.remaining_amount', '>', 0)
                ->whereHas('batch', fn ($q) => $q->where('status', 'posted'))
                ->lockForUpdate()
                ->get();

            $candidatePayslips = $candidatePayslips->merge($referencedPayslips);
        } elseif ($detail->reference_type === PayrollBatch::class && $detail->reference_id) {
            $batchPayslips = Payslip::where('payslips.payroll_batch_id', (int) $detail->reference_id)
                ->where('payslips.employee_id', $employeeId)
                ->where('payslips.remaining_amount', '>', 0)
                ->whereHas('batch', fn ($q) => $q->where('status', 'posted'))
                ->orderBy('payslips.id', 'asc')
                ->lockForUpdate()
                ->get();

            $candidatePayslips = $candidatePayslips->merge($batchPayslips);
        }

        $excludedIds = $candidatePayslips->pluck('id')->all();

        $fifoPayslips = Payslip::where('payslips.employee_id', $employeeId)
            ->when(! empty($excludedIds), fn ($q) => $q->whereNotIn('payslips.id', $excludedIds))
            ->where('payslips.remaining_amount', '>', 0)
            ->whereHas('batch', fn ($q) => $q->where('status', 'posted'))
            ->orderBy('payslips.id', 'asc')
            ->lockForUpdate()
            ->get();

        $openPayslips = $candidatePayslips->merge($fifoPayslips);

        foreach ($openPayslips as $openPayslip) {
            if ($remainingToApply <= 0.0001) {
                break;
            }

            $oldRemaining = round((float) $openPayslip->remaining_amount, 2);
            $applied = round(min($oldRemaining, $remainingToApply), 2);

            if ($applied <= 0.0) {
                continue;
            }

            $openPayslip->update([
                'remaining_amount' => round(max(0.0, $oldRemaining - $applied), 2),
            ]);

            PayslipSettlement::create([
                'source_batch_id'   => null,
                'voucher_id'        => $voucher->id,
                'target_payslip_id' => $openPayslip->id,
                'employee_id'       => $employeeId,
                'amount'            => $applied,
            ]);

            $remainingToApply = round($remainingToApply - $applied, 2);
        }
    }
}