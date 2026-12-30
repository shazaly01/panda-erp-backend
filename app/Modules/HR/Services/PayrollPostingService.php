<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\CostCenterRequirementService;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Core\Services\SequenceService;
use App\Modules\HR\Enums\DisbursementMode;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\LoanInstallment;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\PayrollBatch;
use App\Modules\HR\Models\PayrollInput;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Models\PayslipSettlement;
use App\Modules\HR\Models\SalaryRule;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PayrollPostingService
{
    public function __construct(
        protected PayrollService $payrollService,
        protected ScheduleResolutionService $scheduleResolutionService,
        protected AccountMappingService $accountMappingService,
        protected JournalEntryService $journalEntryService,
        protected SequenceService $sequenceService,
        protected CostCenterRequirementService $costCenterRequirement
    ) {}

    /**
     * اعتماد مسير الرواتب أو تحديث مسير قائم وترحيله مالياً للمحاسبة (مع دعم التوزيع التراكمي والصرف المباشر من البنك/الخزينة)
     */
    public function postPayrollBatch(
        $employees,
        PayPeriod $period,
        PayrollRunType $runType,
        string $description,
        ?int $editingBatchId = null,
        ?float $disbursedAmount = null,
        ?float $disbursementPercentage = null,
        ?DisbursementMode $disbursementMode = null,
        ?int $bankAccountId = null,
        ?int $boxId = null
    ): PayrollBatch {
        return DB::transaction(function () use (
            $employees,
            $period,
            $runType,
            $description,
            $editingBatchId,
            $disbursedAmount,
            $disbursementPercentage,
            $disbursementMode,
            $bankAccountId,
            $boxId
        ): PayrollBatch {
            $effectiveMode = $disbursementMode ?? DisbursementMode::CurrentFirst;

            // 1. قفل سجل الفترة المالية لمنع التداخل المتزامن والتحقق من حالتها
            $lockedPeriod = PayPeriod::where('id', $period->id)->lockForUpdate()->firstOrFail();

            if ($editingBatchId === null && $lockedPeriod->status === 'closed') {
                throw new Exception("فشل الاعتماد: الفترة المالية ({$lockedPeriod->name}) مغلقة ولا يمكن إنشاء مسير جديد عليها.");
            }

            $employeeIds = $employees->pluck('id')->all();
            if (empty($employeeIds)) {
                throw new Exception("يجب اختيار موظف واحد على الأقل لاعتماد المسير.");
            }

            // 2. في حالة تعديل مسير قائم: التحقق من القفل الزمني وعكس تسويات التراكمي وفك ربط الحركات السابقة
            $existingBatch = null;
            if ($editingBatchId !== null) {
                $existingBatch = PayrollBatch::with(['payPeriod', 'journalEntry', 'disbursementJournalEntry.details', 'settlements'])
                    ->where('id', $editingBatchId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $existingBatch->pay_period_id !== (int) $lockedPeriod->id || $existingBatch->run_type !== $runType->value) {
                    throw new Exception("فشل التحديث: بيانات الفترة أو نوع المسير لا تتطابق مع المسير المحدد للتعديل.");
                }

                if (!$existingBatch->isEditable()) {
                    throw new Exception("فشل التحديث: لا يمكن تعديل هذا المسير لوجود مسير أحدث معتمد أو لأنه ملغي.");
                }

                // منع تعديل مسير مرتبط بسندات صرف محاسبية مرحّلة حمايةً للنزاهة المحاسبية
                $this->ensureNoPostedLinkedVouchers($existingBatch, 'تعديل');

                // عكس أي تسويات تراكمي سابقة نفذها هذا المسير على القسائم الأقدم قبل إعادة الاحتساب
                $this->reverseBatchSettlements($existingBatch, forceDelete: true);

                // فك ربط أقساط السلف والمدخلات المتغيرة المرتبطة بهذا المسير لإعادة احتسابها بدقة
                $revertedLoanIds = LoanInstallment::where('payroll_batch_id', $existingBatch->id)
                    ->where('status', 'deducted')
                    ->pluck('loan_id')
                    ->unique()
                    ->all();

                LoanInstallment::where('payroll_batch_id', $existingBatch->id)
                    ->where('status', 'deducted')
                    ->update([
                        'status'           => 'pending',
                        'payroll_batch_id' => null,
                    ]);

                $this->syncLoanCompletionStatuses($revertedLoanIds);

                PayrollInput::where('payroll_batch_id', $existingBatch->id)
                    ->update([
                        'is_processed'     => false,
                        'payroll_batch_id' => null,
                    ]);

                // حذف قسائم الرواتب القديمة نهائياً (Hard Delete) لإعادة تنزيلها محدثة
                $existingBatch->payslips()->delete();
            }

            // 3. الحماية من الترحيل المزدوج لنفس الموظف في مسيرات أخرى لنفس الفترة ونوع المسير
            $alreadyPostedEmployees = Payslip::with('employee:id,full_name')
                ->whereIn('employee_id', $employeeIds)
                ->whereHas('batch', function ($query) use ($lockedPeriod, $runType, $editingBatchId): void {
                    $query->where('status', 'posted')
                          ->where('pay_period_id', $lockedPeriod->id)
                          ->where('run_type', $runType->value);

                    if ($editingBatchId !== null) {
                        $query->where('id', '!=', $editingBatchId);
                    }
                })
                ->get();

            if ($alreadyPostedEmployees->isNotEmpty()) {
                $names = $alreadyPostedEmployees
                    ->map(fn (Payslip $slip) => $slip->employee?->full_name ?? "#{$slip->employee_id}")
                    ->unique()
                    ->implode('، ');

                throw new Exception("فشل الاعتماد: تم ترحيل رواتب الموظفين التاليين مسبقاً في مسير آخر لهذه الفترة ونوع المسير: ({$names}).");
            }

            // 4. التحقق الاستباقي من الربط المحاسبي لحساب الرواتب المستحقة
            $payableAccountId = $this->accountMappingService->getAccountId('hr_salaries_payable');
            if (!$payableAccountId) {
                throw new Exception("فشل الاعتماد: حساب الرواتب المستحقة (hr_salaries_payable) غير مربوط في شجرة الحسابات!");
            }

            $groupedDebits = [];
            $groupedCredits = [];
            $employeePayables = [];
            $employeeLedgerAccounts = Account::where('subledger_type', SubledgerType::EmployeeAdvance->value)
                ->pluck('id')
                ->flip()
                ->all();
            // حسابات قائمة الدخل (إيرادات/مصروفات) والحسابات المُلزِمة بمركز تكلفة: وحدها تحمل مركز تكلفة الموظف،
            // بما فيها الاستقطاعات المقيدة عليها
            $costCenterAccounts = Account::whereIn('type', [AccountType::REVENUE->value, AccountType::EXPENSE->value])
                ->pluck('id')
                ->flip()
                ->all() + $this->costCenterRequirement->requiredAccountIds();
            $departmentCostCenters = $this->departmentCostCenters();
            $computedPayslips = [];
            $totalBatchNet = 0.0;
            $totalBatchArrears = 0.0;

            $startDate = $lockedPeriod->start_date->format('Y-m-d');
            $endDate = $lockedPeriod->end_date->format('Y-m-d');
            $laterTransfers = EmployeeAction::departmentsBeforeLaterMoves($employeeIds, $endDate);

            // التحميل المسبق لبيانات الجدولة والاستثناءات لتسريع المعالجة الجماعية
            $this->scheduleResolutionService->preloadForPeriod($employeeIds, $startDate, $endDate);

            // 5. إنشاء أو تحديث رأس المسير (Payroll Batch Header) مع الاحتفاظ بنفس الرقم التسلسلي
            if ($existingBatch !== null) {
                $existingBatch->update([
                    'name'              => mb_substr($description, 0, 255),
                    'status'            => 'posted',
                    'disbursement_mode' => $effectiveMode->value,
                    'approved_at'       => now(),
                    'approved_by'       => Auth::id(),
                ]);
                $payrollBatch = $existingBatch;
            } else {
                $batchNumber = $this->sequenceService->generateNumber('hr_payroll_batch');
                $payrollBatch = PayrollBatch::create([
                    'number'                  => $batchNumber,
                    'name'                    => mb_substr($description, 0, 255),
                    'pay_period_id'           => $lockedPeriod->id,
                    'run_type'                => $runType->value,
                    'status'                  => 'posted',
                    'disbursed_amount'        => 0,
                    'disbursement_percentage' => 100.00,
                    'disbursement_mode'       => $effectiveMode->value,
                    'approved_at'             => now(),
                    'approved_by'             => Auth::id(),
                ]);
            }

            $rules = SalaryRule::with([
                'account:id,is_active,is_transactional',
                'creditAccount:id,is_active,is_transactional',
            ])->get()->keyBy('code');

            foreach ($employees as $employee) {
                // التحقق من أهلية الموظف ومطابقة عقده لمجموعة دفع الفترة
                $contract = $employee->payableContractFor($lockedPeriod);
                if (!$contract) {
                    throw new Exception($employee->status?->hasLeft()
                        ? "لا يمكن ترحيل راتب الموظف ({$employee->full_name}) لأن حالته الوظيفية منتهية أو مفصول ولم يعمل في هذه الفترة."
                        : "الموظف ({$employee->full_name}) لا يملك عقداً نشطاً متوافقاً مع مجموعة دفع وتواريخ الفترة ({$lockedPeriod->name}).");
                }

                // تكلفة الراتب على القسم الذي كان فيه الموظف آخر الفترة، ولو نُقل بعدها
                $departmentId = $laterTransfers[$employee->id] ?? $employee->department_id;
                $costCenterId = $departmentId !== null
                    ? ($departmentCostCenters[(int) $departmentId] ?? null)
                    : null;

                // احتساب قسيمة راتب الموظف
                $payslipData = $this->payrollService->previewPayslip($employee, $lockedPeriod, $runType);
                $netSalary = round((float) $payslipData['totals']['net_salary'], 2);
                $previousUnpaid = round((float) ($payslipData['disbursement']['previous_unpaid_balance'] ?? 0.0), 2);
                $paymentMethod = (string) ($payslipData['payment_method'] ?? PaymentMethod::Bank->value);

                // منع اعتماد صافي راتب سالب
                if ($netSalary < 0) {
                    throw new Exception("فشل الاعتماد: صافي راتب الموظف ({$employee->full_name}) سالب ({$netSalary}). يرجى مراجعة الاستقطاعات أو تأجيل جزء منها.");
                }

                $totalBatchNet = round($totalBatchNet + $netSalary, 2);
                $totalBatchArrears = round($totalBatchArrears + $previousUnpaid, 2);

                $computedPayslips[] = [
                    'employee_id'                => $employee->id,
                    'employee_name'              => $employee->full_name,
                    'basic_salary'               => $payslipData['contract_basic'],
                    'total_allowances'           => $payslipData['totals']['total_allowances'],
                    'total_deductions'           => $payslipData['totals']['total_deductions'],
                    'net_before_post_deductions' => $payslipData['totals']['net_before_post_deductions'],
                    'post_net_deductions'        => $payslipData['totals']['total_post_net_deductions'],
                    'net_salary'                 => $netSalary,
                    'previous_unpaid_balance'    => $previousUnpaid,
                    'payment_method'             => $paymentMethod,
                    'details'                    => $payslipData['lines'],
                ];

                // 6. تجميع الحسابات المدينة والدائنة حسب التوجيه المحاسبي (إثبات 100% من الاستحقاق)
                foreach ($payslipData['lines'] as $line) {
                    $code = $line['code'];
                    $amount = round((float) $line['amount'], 2);

                    if ($amount <= 0) {
                        continue;
                    }

                    $rule = $rules->get($code);
                    if (!$rule) {
                        throw new Exception("قاعدة الراتب ({$code}) غير موجودة في النظام!");
                    }

                    $accountId = $this->resolveRuleAccountId($rule, isCredit: false);

                    // الحسابات ذات الدفتر المساعد للموظفين (مثل سلف وعهد الموظفين) تُسجَّل لكل موظف على حدة
                    // حتى ينخفض رصيد سلفة الموظف نفسه بقيمة القسط المستقطع، وبقية الحسابات تُجمَّع كالمعتاد.
                    // مركز التكلفة يُطبَّق على حسابات قائمة الدخل في الطرفين (مثل خصم الإجازات من الرواتب، وإيراد الجزاءات)
                    if ($line['category'] === SalaryRuleCategory::Allowance->value) {
                        $this->ensureEmployeeCostCenter($employee, $costCenterId, $accountId);
                        $this->accumulatePayrollLine($groupedDebits, $accountId, $costCenterId, $amount, $employee, $employeeLedgerAccounts, $costCenterAccounts);
                    } elseif ($line['category'] === SalaryRuleCategory::Deduction->value) {
                        $this->ensureEmployeeCostCenter($employee, $costCenterId, $accountId);
                        $this->accumulatePayrollLine($groupedCredits, $accountId, $costCenterId, $amount, $employee, $employeeLedgerAccounts, $costCenterAccounts);
                    } elseif ($line['category'] === SalaryRuleCategory::CompanyContribution->value) {
                        $this->ensureEmployeeCostCenter($employee, $costCenterId, $accountId);
                        $this->accumulatePayrollLine($groupedDebits, $accountId, $costCenterId, $amount, $employee, $employeeLedgerAccounts, $costCenterAccounts);

                        $creditAccountId = $this->resolveRuleAccountId($rule, isCredit: true);

                        $this->ensureEmployeeCostCenter($employee, $costCenterId, $creditAccountId);
                        $this->accumulatePayrollLine($groupedCredits, $creditAccountId, $costCenterId, $amount, $employee, $employeeLedgerAccounts, $costCenterAccounts);
                    }
                }

                // إثبات كامل صافي الراتب كرصيد دائن في حساب الموظف (ليظل المتبقي غير المصروف مديونية له في ذمة الشركة)
                if ($netSalary > 0) {
                    $employeePayables[] = new JournalEntryDetailDto(
                        account_id: $payableAccountId,
                        debit: 0,
                        credit: $netSalary,
                        description: "رواتب مستحقة - {$employee->full_name}",
                        party_type: Employee::class,
                        party_id: (string) $employee->id,
                        cost_center_id: null
                    );
                }

                // 7. إغلاق أقساط السلف والمدخلات المالية التي استُهلكت فعلياً في بنود القسيمة فقط وربطها برقم المسير
                if ($runType === PayrollRunType::Regular) {
                    $consumedInstallmentIds = $payslipData['consumed']['loan_installment_ids'] ?? [];
                    $consumedInputIds = $payslipData['consumed']['payroll_input_ids'] ?? [];

                    if (!empty($consumedInstallmentIds)) {
                        $consumedInstallmentsQuery = LoanInstallment::whereIn('id', $consumedInstallmentIds)
                            ->where('status', 'pending');

                        $deductedLoanIds = (clone $consumedInstallmentsQuery)->pluck('loan_id')->unique()->all();

                        $consumedInstallmentsQuery->update([
                            'status'           => 'deducted',
                            'payroll_batch_id' => $payrollBatch->id,
                        ]);

                        $this->syncLoanCompletionStatuses($deductedLoanIds);
                    }

                    if (!empty($consumedInputIds)) {
                        PayrollInput::whereIn('id', $consumedInputIds)
                            ->where('employee_id', $employee->id)
                            ->where('is_processed', false)
                            ->update([
                                'is_processed'     => true,
                                'payroll_batch_id' => $payrollBatch->id,
                            ]);
                    }
                }
            }

            // 8. حساب وتوزيع مبلغ الصرف الفعلي (الشهر الحالي + التراكمي حسب السياسة المختارة) مع جبر فروقات التقريب
            [$effectiveDisbursed, $effectivePercentage] = $this->resolveDisbursementTotals(
                $totalBatchNet,
                $totalBatchArrears,
                $disbursedAmount,
                $disbursementPercentage,
                $effectiveMode
            );

            $payrollBatch->update([
                'disbursed_amount'        => $effectiveDisbursed,
                'disbursement_percentage' => $effectivePercentage,
                'disbursement_mode'       => $effectiveMode->value,
            ]);

            $this->persistDistributedPayslips(
                $payrollBatch,
                $computedPayslips,
                $totalBatchNet,
                $totalBatchArrears,
                $effectiveDisbursed,
                $effectiveMode
            );

            // 9. بناء أطراف القيد المحاسبي المزدوج للاستحقاق (100%)
            $journalDetails = [];

            foreach ($groupedDebits as $debit) {
                $journalDetails[] = new JournalEntryDetailDto(
                    account_id: $debit['account_id'],
                    debit: $debit['amount'],
                    credit: 0,
                    cost_center_id: $debit['cost_center_id'],
                    description: $debit['employee_name']
                        ? "مسير رواتب - {$debit['employee_name']} - {$description}"
                        : "مصروفات مسير رواتب - {$description}",
                    party_type: $debit['party_id'] ? Employee::class : null,
                    party_id: $debit['party_id']
                );
            }

            foreach ($groupedCredits as $credit) {
                $journalDetails[] = new JournalEntryDetailDto(
                    account_id: $credit['account_id'],
                    debit: 0,
                    credit: $credit['amount'],
                    cost_center_id: $credit['cost_center_id'],
                    description: $credit['employee_name']
                        ? "استقطاع مسير رواتب - {$credit['employee_name']} - {$description}"
                        : "استقطاعات والتزامات مسير رواتب - {$description}",
                    party_type: $credit['party_id'] ? Employee::class : null,
                    party_id: $credit['party_id']
                );
            }

            $journalDetails = array_merge($journalDetails, $employeePayables);

            if (empty($journalDetails)) {
                throw new Exception("فشل الاعتماد: لا توجد أي مبالغ مالية مستحقة لإنشاء قيد محاسبي لهذا المسير.");
            }

            // 10. إنشاء القيد المحاسبي للاستحقاق أو تحديث القيد القائم بنفس رقمه التسلسلي
            $defaultCurrencyId = (int) config('accounting.default_currency_id', 1);

            $journalEntryDto = new JournalEntryDto(
                date: $endDate,
                details: $journalDetails,
                description: $description,
                currency_id: $defaultCurrencyId,
                source: EntrySource::Payroll->value,
                reference_type: PayrollBatch::class,
                reference_id: (int) $payrollBatch->id
            );

            if ($existingBatch !== null && $existingBatch->journalEntry !== null) {
                $this->journalEntryService->updatePostedSystemEntry($existingBatch->journalEntry, $journalEntryDto);
            } else {
                $journalEntry = $this->journalEntryService->createEntry($journalEntryDto);
                $journalEntry = $this->journalEntryService->postEntry($journalEntry);

                $payrollBatch->update([
                    'journal_entry_id' => $journalEntry->id,
                ]);
            }

            // 10-ب. تنفيذ أو تحديث قيد الصرف المحاسبي المباشر من البنك/الخزينة إن تم تحديد مصدر الصرف
            $effectiveBankId = $bankAccountId ?? ($existingBatch?->disbursement_journal_entry_id ? $existingBatch->bank_account_id : null);
            $effectiveBoxId = $boxId ?? ($existingBatch?->disbursement_journal_entry_id ? $existingBatch->box_id : null);

            if ($effectiveBankId !== null || $effectiveBoxId !== null) {
                if ($effectiveDisbursed <= 0) {
                    if ($existingBatch?->disbursement_journal_entry_id !== null) {
                        throw new Exception("لا يمكن تعديل مبلغ الصرف إلى صفر لمسير تم ترحيل قيد صرفه المحاسبي مسبقاً. يرجى استخدام التراجع (Rollback) بدلاً من ذلك.");
                    }
                } else {
                    $this->postOrUpdateDisbursementEntry(
                        $payrollBatch->refresh(),
                        $effectiveBankId,
                        $effectiveBoxId,
                        $endDate
                    );
                }
            }

            // 11. إغلاق الفترة المالية تلقائياً عند اكتمال ترحيل كافة الموظفين المؤهلين في الفترة
            if ($runType === PayrollRunType::Regular) {
                $remainingEligibleCount = $this->payrollService
                    ->getEligibleEmployees($lockedPeriod, $runType)
                    ->where('is_processed', false)
                    ->count();

                if ($remainingEligibleCount === 0) {
                    $lockedPeriod->update(['status' => 'closed']);
                } else {
                    $lockedPeriod->update(['status' => 'open']);
                }
            }

            return $payrollBatch->refresh();
        });
    }

    /**
     * تسجيل وترحيل قيد الصرف المحاسبي المباشر لمسير معتمد مسبقاً (من نفس شاشة مسير الرواتب)
     */
    public function disbursePayrollBatch(
        PayrollBatch $batch,
        ?int $bankAccountId,
        ?int $boxId,
        ?string $disbursementDate = null
    ): PayrollBatch {
        return DB::transaction(function () use ($batch, $bankAccountId, $boxId, $disbursementDate): PayrollBatch {
            $lockedBatch = PayrollBatch::with(['payPeriod', 'payslips.employee', 'disbursementJournalEntry.details'])
                ->where('id', $batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedBatch->status !== 'posted') {
                throw new Exception("لا يمكن صرف مسير غير معتمد أو ملغي.");
            }

            if ((float) $lockedBatch->disbursed_amount <= 0) {
                throw new Exception("لا يوجد مبلغ مقرر صرفه في هذا المسير (المبلغ المصروف = 0).");
            }

            if ($bankAccountId === null && $boxId === null) {
                throw new Exception("يجب تحديد حساب بنكي أو خزينة واحدة على الأقل لتسجيل الصرف.");
            }

            $date = $disbursementDate ?: ($lockedBatch->payPeriod?->end_date?->format('Y-m-d') ?? now()->toDateString());

            $this->postOrUpdateDisbursementEntry($lockedBatch, $bankAccountId, $boxId, $date);

            return $lockedBatch->refresh();
        });
    }

    /**
     * إنشاء أو تحديث قيد الصرف المحاسبي المباشر: مدين ذمم الموظفين (21301) / دائن البنك و/أو الخزينة
     */
    protected function postOrUpdateDisbursementEntry(
        PayrollBatch $batch,
        ?int $bankAccountId,
        ?int $boxId,
        string $date
    ): ?JournalEntry {
        $batch->loadMissing(['payslips.employee:id,full_name', 'disbursementJournalEntry.details']);

        $payableAccountId = $this->accountMappingService->getAccountId('hr_salaries_payable');
        if (!$payableAccountId) {
            throw new Exception("فشل الصرف: حساب الرواتب المستحقة (hr_salaries_payable) غير مربوط في شجرة الحسابات!");
        }

        $bankTotal = 0.0;
        $cashTotal = 0.0;
        $debitLines = [];

        foreach ($batch->payslips as $payslip) {
            $paid = round((float) $payslip->paid_amount, 2);
            if ($paid <= 0) {
                continue;
            }

            $method = $payslip->payment_method instanceof PaymentMethod
                ? $payslip->payment_method->value
                : (string) ($payslip->payment_method ?? PaymentMethod::Bank->value);

            if ($method === PaymentMethod::Cash->value) {
                $cashTotal = round($cashTotal + $paid, 2);
            } else {
                $bankTotal = round($bankTotal + $paid, 2);
            }

            $empName = $payslip->employee?->full_name ?? "#{$payslip->employee_id}";
            $debitLines[] = new JournalEntryDetailDto(
                account_id: $payableAccountId,
                debit: $paid,
                credit: 0,
                description: "صرف راتب - {$empName} ({$batch->number})",
                party_type: Employee::class,
                party_id: (string) $payslip->employee_id,
                cost_center_id: null
            );
        }

        $totalPaid = round($bankTotal + $cashTotal, 2);
        if ($totalPaid <= 0 || empty($debitLines)) {
            return null;
        }

        // تحديد مبالغ الصرف لكل مصدر بمرونة تامة (بنك + خزينة معاً، أو مصدر واحد يغطي الجميع)
        $creditFromBank = 0.0;
        $creditFromBox = 0.0;

        if ($bankAccountId !== null && $boxId !== null) {
            $creditFromBank = $bankTotal;
            $creditFromBox = $cashTotal;
        } elseif ($bankAccountId !== null) {
            $creditFromBank = $totalPaid;
        } elseif ($boxId !== null) {
            $creditFromBox = $totalPaid;
        }

        // استرداد المبالغ الدائنة السابقة على نفس الحسابات في حالة تحديث قيد صرف قائم لتجنب خطأ رصيد غير كافٍ
        $previousCreditsByAccount = [];
        if ($batch->disbursementJournalEntry && $batch->disbursementJournalEntry->status === EntryStatus::Posted) {
            foreach ($batch->disbursementJournalEntry->details as $prevDetail) {
                if ((float) $prevDetail->credit > 0) {
                    $accId = (int) $prevDetail->account_id;
                    $previousCreditsByAccount[$accId] = round((float) ($previousCreditsByAccount[$accId] ?? 0.0) + (float) $prevDetail->credit, 2);
                }
            }
        }

        $creditLines = [];

        if ($creditFromBank > 0 && $bankAccountId !== null) {
            $bank = BankAccount::findOrFail($bankAccountId);
            if (!$bank->account_id) {
                throw new Exception("الحساب البنكي ({$bank->bank_name}) غير مربوط بحساب مالي في شجرة الحسابات.");
            }
            $this->ensureSufficientBalance(
                (int) $bank->account_id,
                $creditFromBank,
                "الحساب البنكي ({$bank->bank_name} - {$bank->account_number})",
                (float) ($previousCreditsByAccount[(int) $bank->account_id] ?? 0.0)
            );

            $creditLines[] = new JournalEntryDetailDto(
                account_id: (int) $bank->account_id,
                debit: 0,
                credit: $creditFromBank,
                description: "تحويل رواتب موظفي البنك - {$batch->name} ({$batch->number})",
                party_type: BankAccount::class,
                party_id: (string) $bank->id,
                cost_center_id: $bank->branch_id ? (int) $bank->branch_id : null
            );
        }

        if ($creditFromBox > 0 && $boxId !== null) {
            $box = Box::findOrFail($boxId);
            if (!$box->account_id) {
                throw new Exception("الخزينة ({$box->name}) غير مربوطة بحساب مالي في شجرة الحسابات.");
            }
            $this->ensureSufficientBalance(
                (int) $box->account_id,
                $creditFromBox,
                "الخزينة ({$box->name})",
                (float) ($previousCreditsByAccount[(int) $box->account_id] ?? 0.0)
            );

            $creditLines[] = new JournalEntryDetailDto(
                account_id: (int) $box->account_id,
                debit: 0,
                credit: $creditFromBox,
                description: "صرف رواتب نقدي (كاش) - {$batch->name} ({$batch->number})",
                party_type: Box::class,
                party_id: (string) $box->id,
                cost_center_id: $box->branch_id ? (int) $box->branch_id : null
            );
        }

        $defaultCurrencyId = (int) config('accounting.default_currency_id', 1);
        $disbursementDto = new JournalEntryDto(
            date: $date,
            details: array_merge($debitLines, $creditLines),
            description: "صرف مسير الرواتب ({$batch->number}) - {$batch->name}",
            currency_id: $defaultCurrencyId,
            source: EntrySource::Payroll->value,
            reference_type: PayrollBatch::class,
            reference_id: (int) $batch->id
        );

        if ($batch->disbursementJournalEntry !== null) {
            $entry = $this->journalEntryService->updatePostedSystemEntry($batch->disbursementJournalEntry, $disbursementDto);
        } else {
            $entry = $this->journalEntryService->createEntry($disbursementDto);
            $entry = $this->journalEntryService->postEntry($entry);
        }

        $batch->update([
            'bank_account_id'               => $bankAccountId,
            'box_id'                        => $boxId,
            'disbursement_journal_entry_id' => $entry->id,
            'disbursed_at'                  => now(),
        ]);

        return $entry;
    }

    /**
     * تجميع مبلغ بند راتب في سطر القيد المناسب:
     * حساب الدفتر المساعد للموظفين يُفرد لكل موظف بطرفه، وبقية الحسابات تُجمَّع على (الحساب + مركز التكلفة)،
     * ومركز التكلفة يُسجَّل على حسابات قائمة الدخل والحسابات المُلزِمة به فقط (بقية حسابات الميزانية كالسلف والمستحقات تخص الشركة كلها)
     *
     * @param array<string, array{account_id: int, cost_center_id: ?int, amount: float, party_id: ?string, employee_name: ?string}> $bucket
     * @param array<int, int> $employeeLedgerAccounts
     * @param array<int, int|true> $costCenterAccounts
     */
    protected function accumulatePayrollLine(
        array &$bucket,
        int $accountId,
        int|string|null $costCenterId,
        float $amount,
        Employee $employee,
        array $employeeLedgerAccounts,
        array $costCenterAccounts
    ): void {
        $costCenterId = $costCenterId !== null && isset($costCenterAccounts[$accountId]) ? (int) $costCenterId : null;
        $isEmployeeLedger = isset($employeeLedgerAccounts[$accountId]);
        $partyId = $isEmployeeLedger ? (string) $employee->id : null;
        $key = "{$accountId}_{$costCenterId}_" . ($partyId ?? '');

        if (!isset($bucket[$key])) {
            $bucket[$key] = [
                'account_id'     => $accountId,
                'cost_center_id' => $costCenterId,
                'amount'         => 0.0,
                'party_id'       => $partyId,
                'employee_name'  => $isEmployeeLedger ? $employee->full_name : null,
            ];
        }

        $bucket[$key]['amount'] = round($bucket[$key]['amount'] + $amount, 2);
    }

    /**
     * إيقاف الاعتماد برسالة تحدد الموظف إذا كان بلا مركز تكلفة وبند راتبه على حساب يتطلب مركز تكلفة
     */
    protected function ensureEmployeeCostCenter(Employee $employee, ?int $costCenterId, int $accountId): void
    {
        if ($costCenterId !== null || !$this->costCenterRequirement->requiresCostCenter($accountId)) {
            return;
        }

        $account = Account::find($accountId);
        $accountLabel = $account ? "{$account->code} - {$account->name}" : "#{$accountId}";

        throw new Exception(
            "فشل الاعتماد: الموظف ({$employee->full_name}) غير مرتبط بمركز تكلفة، والحساب ({$accountLabel}) يتطلب مركز تكلفة. "
            . "اربط قسم الموظف (أو إحدى الإدارات التي يتبعها) بمركز تكلفة من شاشة الأقسام."
        );
    }

    /**
     * مركز التكلفة الفعلي لكل قسم: مركزه المباشر، وإلا مركز أقرب قسم أب مربوط بمركز (الأقسام الفرعية ترث مركز إدارتها)
     *
     * @return array<int, int|null> مفهرسة بمعرّف القسم
     */
    protected function departmentCostCenters(): array
    {
        $costCenters = [];

        // الترتيب الشجري يضمن معالجة الأب قبل أبنائه؛ والأقسام المحذوفة مؤقتاً تُشمل لأن موظفيها قد يبقون عليها
        foreach (Department::withTrashed()->defaultOrder()->get(['id', 'parent_id', 'cost_center_id', '_lft']) as $department) {
            $costCenters[(int) $department->id] = $department->cost_center_id !== null
                ? (int) $department->cost_center_id
                : ($department->parent_id !== null ? ($costCenters[(int) $department->parent_id] ?? null) : null);
        }

        return $costCenters;
    }

    /**
     * استخراج معرف الحساب المحاسبي لقاعدة الراتب: يعتمد الحساب المباشر من شجرة الحسابات أولاً ثم التوجيه القديم كـ Fallback
     */
    protected function resolveRuleAccountId(SalaryRule $rule, bool $isCredit = false): int
    {
        $directAccountId = $isCredit ? $rule->credit_account_id : $rule->account_id;
        $directAccount = $isCredit ? $rule->creditAccount : $rule->account;
        $mappingKey = $isCredit ? $rule->credit_account_mapping_key : $rule->account_mapping_key;
        $sideLabel = $isCredit ? 'الطرف الدائن لقاعدة مساهمة الشركة' : 'قاعدة الراتب';

        if ($directAccountId !== null) {
            if (!$directAccount || !$directAccount->is_active || !$directAccount->is_transactional) {
                throw new Exception("الحساب المحاسبي المباشر المرتبط بـ {$sideLabel} ({$rule->code}) غير نشط أو حساب رئيسي غير حركي.");
            }

            return (int) $directAccountId;
        }

        if (!empty($mappingKey)) {
            $mappedId = $this->accountMappingService->getAccountId($mappingKey);
            if ($mappedId) {
                return (int) $mappedId;
            }

            throw new Exception("التوجيه المحاسبي ({$mappingKey}) الخاص بـ {$sideLabel} ({$rule->code}) غير مربوط بحساب مالي فعال!");
        }

        throw new Exception("{$sideLabel} ({$rule->code}) غير مربوطة بحساب في شجرة الحسابات!");
    }

    /**
     * التحقق من كفاية رصيد الحساب البنكي أو الخزينة قبل تنفيذ قيد الصرف
     */
    protected function ensureSufficientBalance(
        int $accountId,
        float $amount,
        string $sourceLabel,
        float $creditBackAmount = 0.0
    ): void {
        $account = Account::whereKey($accountId)->lockForUpdate()->firstOrFail();
        $availableBalance = round($account->getCurrentBalance() + $creditBackAmount, 4);

        if ($amount > ($availableBalance + 0.0001)) {
            $formattedBalance = number_format($availableBalance, 2);
            $formattedAmount = number_format($amount, 2);
            throw new Exception("رصيد {$sourceLabel} غير كافٍ لإتمام صرف الرواتب. الرصيد المتاح: {$formattedBalance}، والمبلغ المطلوب صرفه: {$formattedAmount}.");
        }
    }

    /**
     * احتساب إجمالي المبلغ المصروف ونسبة الصرف المئوية المعتمدة للمسير (مع دعم الفائض لتغطية التراكمي)
     *
     * @return array{0: float, 1: float}
     */
    protected function resolveDisbursementTotals(
        float $totalBatchNet,
        float $totalBatchArrears,
        ?float $disbursedAmount,
        ?float $disbursementPercentage,
        DisbursementMode $mode
    ): array {
        $totalBatchDue = round($totalBatchNet + $totalBatchArrears, 2);

        if ($totalBatchDue <= 0) {
            return [0.0, 100.00];
        }

        if ($disbursedAmount !== null) {
            $clampedAmount = max(0.0, min($totalBatchDue, round($disbursedAmount, 2)));
            $denominator = ($mode === DisbursementMode::CumulativeProportional && $totalBatchDue > 0)
                ? $totalBatchDue
                : ($totalBatchNet > 0 ? $totalBatchNet : $totalBatchDue);
            $percentage = round(($clampedAmount / $denominator) * 100, 2);

            return [$clampedAmount, $percentage];
        }

        if ($disbursementPercentage !== null) {
            $clampedPercentage = max(0.0, round($disbursementPercentage, 2));
            $base = ($mode === DisbursementMode::CumulativeProportional)
                ? $totalBatchDue
                : $totalBatchNet;
            $amount = round(min($totalBatchDue, $base * ($clampedPercentage / 100.0)), 2);

            return [$amount, $clampedPercentage];
        }

        return [$totalBatchNet, 100.00];
    }

    /**
     * حفظ قسائم الرواتب وتوزيع المبلغ المستلم وفق السياسة المختارة (مرحلتان عند الفائض + تسوية FIFO للتراكمي)
     */
    protected function persistDistributedPayslips(
        PayrollBatch $payrollBatch,
        array $computedPayslips,
        float $totalBatchNet,
        float $totalBatchArrears,
        float $effectiveDisbursed,
        DisbursementMode $mode
    ): void {
        $totalBatchDue = round($totalBatchNet + $totalBatchArrears, 2);
        $allocations = [];

        if ($effectiveDisbursed <= 0 || $totalBatchDue <= 0) {
            foreach ($computedPayslips as $idx => $slip) {
                $allocations[$idx] = ['current' => 0.0, 'arrears' => 0.0];
            }
        } elseif ($effectiveDisbursed >= $totalBatchDue) {
            // تغطية كاملة للشهر الحالي وكامل التراكمي السابق
            foreach ($computedPayslips as $idx => $slip) {
                $allocations[$idx] = [
                    'current' => (float) $slip['net_salary'],
                    'arrears' => (float) $slip['previous_unpaid_balance'],
                ];
            }
        } elseif ($effectiveDisbursed >= $totalBatchNet) {
            // الحالة 1 (فائض فوق راتب الشهر الحالي): تغطية الشهر الحالي 100% + توزيع الفائض نسبياً على أصحاب التراكمي فقط
            $surplus = round($effectiveDisbursed - $totalBatchNet, 2);
            $lastArrearsIdx = null;
            foreach ($computedPayslips as $idx => $slip) {
                if ((float) $slip['previous_unpaid_balance'] > 0) {
                    $lastArrearsIdx = $idx;
                }
            }

            $distributedSurplus = 0.0;
            $arrearsRatio = ($totalBatchArrears > 0) ? ($surplus / $totalBatchArrears) : 0.0;

            foreach ($computedPayslips as $idx => $slip) {
                $prevArrears = (float) $slip['previous_unpaid_balance'];
                $paidArrears = 0.0;

                if ($prevArrears > 0 && $surplus > 0) {
                    if ($idx === $lastArrearsIdx) {
                        $paidArrears = round(max(0.0, min($prevArrears, $surplus - $distributedSurplus)), 2);
                    } else {
                        $paidArrears = round(min($prevArrears, $prevArrears * $arrearsRatio), 2);
                        $distributedSurplus = round($distributedSurplus + $paidArrears, 2);
                    }
                }

                $allocations[$idx] = [
                    'current' => (float) $slip['net_salary'],
                    'arrears' => $paidArrears,
                ];
            }
        } elseif ($mode === DisbursementMode::CumulativeProportional) {
            // الحالة 2 (أسلوب 2 عند العجز): توزيع نسبي على إجمالي المستحق التراكمي (الشهر الحالي + السابق)
            $lastPositiveIdx = null;
            foreach ($computedPayslips as $idx => $slip) {
                if (((float) $slip['net_salary'] + (float) $slip['previous_unpaid_balance']) > 0) {
                    $lastPositiveIdx = $idx;
                }
            }

            $distributedSum = 0.0;
            $ratio = ($totalBatchDue > 0) ? ($effectiveDisbursed / $totalBatchDue) : 0.0;

            foreach ($computedPayslips as $idx => $slip) {
                $currentNet = (float) $slip['net_salary'];
                $prevArrears = (float) $slip['previous_unpaid_balance'];
                $empDue = round($currentNet + $prevArrears, 2);

                if ($empDue <= 0) {
                    $share = 0.0;
                } elseif ($idx === $lastPositiveIdx) {
                    $share = round(max(0.0, min($empDue, $effectiveDisbursed - $distributedSum)), 2);
                } else {
                    $share = round(min($empDue, $empDue * $ratio), 2);
                    $distributedSum = round($distributedSum + $share, 2);
                }

                $paidCurrent = round(min($currentNet, $share), 2);
                $paidArrears = round(max(0.0, $share - $paidCurrent), 2);

                $allocations[$idx] = [
                    'current' => $paidCurrent,
                    'arrears' => $paidArrears,
                ];
            }
        } else {
            // الحالة 2 (أسلوب 1 الافتراضي عند العجز): توزيع نسبي متساوٍ على صافي الشهر الحالي فقط
            $lastPositiveIdx = null;
            foreach ($computedPayslips as $idx => $slip) {
                if ((float) $slip['net_salary'] > 0) {
                    $lastPositiveIdx = $idx;
                }
            }

            $distributedSum = 0.0;
            $ratio = ($totalBatchNet > 0) ? ($effectiveDisbursed / $totalBatchNet) : 0.0;

            foreach ($computedPayslips as $idx => $slip) {
                $currentNet = (float) $slip['net_salary'];

                if ($currentNet <= 0) {
                    $paidCurrent = 0.0;
                } elseif ($idx === $lastPositiveIdx) {
                    $paidCurrent = round(max(0.0, min($currentNet, $effectiveDisbursed - $distributedSum)), 2);
                } else {
                    $paidCurrent = round(min($currentNet, $currentNet * $ratio), 2);
                    $distributedSum = round($distributedSum + $paidCurrent, 2);
                }

                $allocations[$idx] = [
                    'current' => $paidCurrent,
                    'arrears' => 0.0,
                ];
            }
        }

        // إنشاء القسائم وتنفيذ تسوية المتأخرات الأقدم أولاً (FIFO)
        foreach ($computedPayslips as $idx => $slip) {
            $currentNet = (float) $slip['net_salary'];
            $prevArrears = (float) $slip['previous_unpaid_balance'];
            $paidCurrent = round((float) ($allocations[$idx]['current'] ?? 0.0), 2);
            $paidArrears = round((float) ($allocations[$idx]['arrears'] ?? 0.0), 2);
            $paidTotal = round($paidCurrent + $paidArrears, 2);
            $remainingCurrent = round(max(0.0, $currentNet - $paidCurrent), 2);
            $closingUnpaid = round(max(0.0, $prevArrears - $paidArrears) + $remainingCurrent, 2);

            $createdPayslip = Payslip::create([
                'payroll_batch_id'           => $payrollBatch->id,
                'employee_id'                => $slip['employee_id'],
                'basic_salary'               => $slip['basic_salary'],
                'total_allowances'           => $slip['total_allowances'],
                'total_deductions'           => $slip['total_deductions'],
                'net_before_post_deductions' => $slip['net_before_post_deductions'],
                'post_net_deductions'        => $slip['post_net_deductions'],
                'net_salary'                 => $currentNet,
                'previous_unpaid_balance'    => $prevArrears,
                'paid_amount'                => $paidTotal,
                'paid_for_current'           => $paidCurrent,
                'paid_for_arrears'           => $paidArrears,
                'remaining_amount'           => $remainingCurrent,
                'closing_unpaid_balance'     => $closingUnpaid,
                'payment_method'             => $slip['payment_method'],
                'details'                    => $slip['details'],
            ]);

            if ($paidArrears > 0) {
                $this->settlePreviousPayslipsFifo(
                    $payrollBatch,
                    (int) $slip['employee_id'],
                    $paidArrears,
                    (int) $createdPayslip->id
                );
            }
        }
    }

    /**
     * تصفية القسائم السابقة المفتوحة للموظف بترتيب الأقدم أولاً (FIFO) وتسجيل قيود التسوية
     */
    protected function settlePreviousPayslipsFifo(
        PayrollBatch $sourceBatch,
        int $employeeId,
        float $amountToSettle,
        int $excludePayslipId
    ): void {
        $remainingToApply = round($amountToSettle, 2);
        if ($remainingToApply <= 0) {
            return;
        }

        $openPayslips = Payslip::where('payslips.employee_id', $employeeId)
            ->where('payslips.id', '!=', $excludePayslipId)
            ->where('payslips.remaining_amount', '>', 0)
            ->whereHas('batch', fn ($q) => $q->where('status', 'posted'))
            ->orderBy('payslips.id', 'asc')
            ->lockForUpdate()
            ->get();

        foreach ($openPayslips as $oldPayslip) {
            if ($remainingToApply <= 0.0001) {
                break;
            }

            $oldRemaining = round((float) $oldPayslip->remaining_amount, 2);
            $applied = round(min($oldRemaining, $remainingToApply), 2);

            if ($applied <= 0) {
                continue;
            }

            $oldPayslip->update([
                'remaining_amount' => round(max(0.0, $oldRemaining - $applied), 2),
            ]);

            PayslipSettlement::create([
                'source_batch_id'   => $sourceBatch->id,
                'target_payslip_id' => $oldPayslip->id,
                'employee_id'       => $employeeId,
                'amount'            => $applied,
            ]);

            $remainingToApply = round($remainingToApply - $applied, 2);
        }
    }

    /**
     * عكس تسويات متأخرات القسائم السابقة عند تعديل أو إلغاء مسير رواتب
     */
    protected function reverseBatchSettlements(PayrollBatch $batch, bool $forceDelete = false): void
    {
        $settlements = PayslipSettlement::where('source_batch_id', $batch->id)
            ->lockForUpdate()
            ->get();

        foreach ($settlements as $settlement) {
            $targetPayslip = Payslip::whereKey($settlement->target_payslip_id)
                ->lockForUpdate()
                ->first();

            if ($targetPayslip) {
                $targetPayslip->update([
                    'remaining_amount' => round((float) $targetPayslip->remaining_amount + (float) $settlement->amount, 2),
                ]);
            }

            if ($forceDelete) {
                $settlement->forceDelete();
            } else {
                $settlement->delete();
            }
        }
    }

    /**
     * إلغاء والتراجع عن مسير الرواتب المعتمد وترحيل قيود عكسية (الاستحقاق + الصرف) وعكس تسويات التراكمي
     */
    public function rollbackPayrollBatch(PayrollBatch $batch, string $reason): bool
    {
        return DB::transaction(function () use ($batch, $reason): bool {
            if ($batch->status !== 'posted') {
                throw new Exception("لا يمكن التراجع عن مسير غير معتمد أو ملغي مسبقاً.");
            }

            // منع التراجع عن مسير مرتبط بسندات صرف محاسبية مرحّلة (بمرجع مباشر أو عبر تسوية قسائمه)
            $this->ensureNoPostedLinkedVouchers($batch, 'التراجع عن');

            $period = $batch->payPeriod;
            if (!$period) {
                throw new Exception("الفترة المالية المرتبطة بهذا المسير غير موجودة.");
            }

            // 1. معالجة القيد المحاسبي للاستحقاق
            if ($batch->journalEntry) {
                $this->reverseJournalEntry(
                    $batch->journalEntry,
                    $batch,
                    $reason,
                    "قيد عكسي لإلغاء مسير الرواتب ({$batch->number}): {$reason}"
                );
            }

            // 1-ب. معالجة القيد المحاسبي للصرف المباشر (إن وجد)
            if ($batch->disbursementJournalEntry) {
                $this->reverseJournalEntry(
                    $batch->disbursementJournalEntry,
                    $batch,
                    $reason,
                    "قيد عكسي لإلغاء صرف مسير الرواتب ({$batch->number}): {$reason}"
                );
            }

            // 2. عكس تسويات متأخرات القسائم الأقدم المستردة ضمن هذا المسير
            $this->reverseBatchSettlements($batch, forceDelete: false);

            // 3. إعادة فتح الفترة المالية واسترجاع الأقساط والمدخلات المرتبطة بالمسير
            if ($batch->run_type === PayrollRunType::Regular->value) {
                $period->update(['status' => 'open']);

                $rollbackLoanIds = LoanInstallment::where('payroll_batch_id', $batch->id)
                    ->where('status', 'deducted')
                    ->pluck('loan_id')
                    ->unique()
                    ->all();

                LoanInstallment::where('payroll_batch_id', $batch->id)
                    ->where('status', 'deducted')
                    ->update([
                        'status'           => 'pending',
                        'payroll_batch_id' => null,
                    ]);

                $this->syncLoanCompletionStatuses($rollbackLoanIds);

                PayrollInput::where('payroll_batch_id', $batch->id)
                    ->update([
                        'is_processed'     => false,
                        'payroll_batch_id' => null,
                    ]);
            }

            // 4. تحديث حالة الدفعة إلى ملغاة دون حذفها لإبقائها في السجل التدقيقي
            $batch->update([
                'status' => 'cancelled',
            ]);

            return true;
        });
    }

    /**
     * مزامنة حالة السلف تلقائياً: إغلاق السلفة إلى completed عند خصم آخر قسط، أو إعادتها لـ paid_to_employee عند عكس القسط
     */
    protected function syncLoanCompletionStatuses(array $loanIds): void
    {
        if (empty($loanIds)) {
            return;
        }

        $loans = Loan::whereIn('id', array_unique($loanIds))
            ->lockForUpdate()
            ->get();

        foreach ($loans as $loan) {
            if (!in_array($loan->status, ['paid_to_employee', 'completed'], true)) {
                continue;
            }

            $hasPendingInstallments = $loan->installments()
                ->where('status', 'pending')
                ->exists();

            if (!$hasPendingInstallments && $loan->status === 'paid_to_employee') {
                $loan->update(['status' => 'completed']);
            } elseif ($hasPendingInstallments && $loan->status === 'completed') {
                $loan->update(['status' => 'paid_to_employee']);
            }
        }
    }

    /**
     * دالة مساعدة لعكس قيد محاسبي مرحّل أو حذف مسودة
     */
    protected function reverseJournalEntry(
        JournalEntry $originalEntry,
        PayrollBatch $batch,
        string $reason,
        string $headerDescription
    ): void {
        $originalEntry->loadMissing('details');

        if ($originalEntry->status === EntryStatus::Posted) {
            $reversalDetails = [];
            foreach ($originalEntry->details as $detail) {
                $reversalDetails[] = new JournalEntryDetailDto(
                    account_id: $detail->account_id,
                    debit: (float) $detail->credit,
                    credit: (float) $detail->debit,
                    description: "قيد عكسي لمسير رواتب [{$batch->number}] - {$reason}",
                    party_type: $detail->party_type,
                    party_id: $detail->party_id ? (string) $detail->party_id : null,
                    cost_center_id: $detail->cost_center_id
                );
            }

            $reversalDto = new JournalEntryDto(
                date: now()->format('Y-m-d'),
                details: $reversalDetails,
                description: $headerDescription,
                currency_id: $originalEntry->currency_id,
                source: EntrySource::Payroll->value,
                reference_type: PayrollBatch::class,
                reference_id: (int) $batch->id
            );

            $reversalEntry = $this->journalEntryService->createEntry($reversalDto);
            $this->journalEntryService->postEntry($reversalEntry);
        } elseif ($originalEntry->status === EntryStatus::Draft) {
            $this->journalEntryService->deleteEntry($originalEntry);
        }
    }

    /**
     * التحقق من عدم وجود سندات صرف محاسبية مرحّلة مرتبطة بالمسير أو بأي من قسائمه قبل التعديل أو التراجع
     */
    protected function ensureNoPostedLinkedVouchers(PayrollBatch $batch, string $actionLabel): void
    {
        $payslipIds = $batch->payslips()->pluck('id')->all();

        $linkedVouchers = Voucher::query()
            ->where('status', VoucherStatus::Posted)
            ->where(function ($query) use ($batch, $payslipIds): void {
                $query->whereHas('details', function ($detailQuery) use ($batch, $payslipIds): void {
                    $detailQuery->where(function ($refQuery) use ($batch, $payslipIds): void {
                        $refQuery->where(function ($batchRef) use ($batch): void {
                            $batchRef->where('reference_type', PayrollBatch::class)
                                ->where('reference_id', $batch->id);
                        });

                        if (!empty($payslipIds)) {
                            $refQuery->orWhere(function ($payslipRef) use ($payslipIds): void {
                                $payslipRef->where('reference_type', Payslip::class)
                                    ->whereIn('reference_id', $payslipIds);
                            });
                        }
                    });
                });

                if (!empty($payslipIds)) {
                    $query->orWhereIn('id', function ($sub) use ($payslipIds): void {
                        $sub->select('voucher_id')
                            ->from('hr_payslip_settlements')
                            ->whereNull('deleted_at')
                            ->whereNotNull('voucher_id')
                            ->whereIn('target_payslip_id', $payslipIds);
                    });
                }
            })
            ->get(['id', 'number']);

        if ($linkedVouchers->isNotEmpty()) {
            $numbersList = $linkedVouchers
                ->map(fn (Voucher $v): string => $v->number ?: "#{$v->id}")
                ->unique()
                ->implode('، ');

            throw new Exception(
                "لا يمكن {$actionLabel} مسير الرواتب ({$batch->number}) لوجود سندات صرف محاسبية مرحّلة مرتبطة به أو بتسوية قسائمه: ({$numbersList}). يرجى إلغاء ترحيل السندات المرتبطة أولاً."
            );
        }
    }
}