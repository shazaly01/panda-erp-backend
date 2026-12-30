<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\LoanInstallment;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoanService
{
    public function __construct(
        protected VoucherService $voucherService,
        protected AccountMappingService $accountMappingService
    ) {}

    /**
     * تعديل السلفة وهي معلقة. بعد الاعتماد لا يغيّر تعديلها أقساطها
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePending(Loan $loan, array $data): Loan
    {
        return DB::transaction(function () use ($loan, $data): Loan {
            $locked = $this->lockPending($loan);
            $locked->update($data);

            return $locked;
        });
    }

    public function withdraw(Loan $loan): void
    {
        DB::transaction(fn () => $this->lockPending($loan)->delete());
    }

    private function lockPending(Loan $loan): Loan
    {
        $locked = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== 'pending') {
            throw ValidationException::withMessages(['loan' => ['لا تُعدّل السلفة أو تُلغى بعد اتخاذ القرار فيها.']]);
        }

        return $locked;
    }

    private function assertNotOwn(Loan $loan, int $approverId): void
    {
        if ($loan->employee?->user_id !== null && (int) $loan->employee->user_id === $approverId) {
            throw new Exception('هذه سلفتك أنت، فيقرر فيها شخص آخر.');
        }
    }

    /**
     * اعتماد السلفة وتوليد جدول الأقساط آلياً
     */
    public function approveLoan(Loan $loan, int $approverId): Loan
    {
        return DB::transaction(function () use ($loan, $approverId): Loan {
            $lockedLoan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();

            if ($lockedLoan->status !== 'pending') {
                throw new Exception("لا يمكن اعتماد هذه السلفة لأن حالتها الحالية: {$lockedLoan->status}");
            }

            $this->assertNotOwn($lockedLoan, $approverId);

            // 1. تحديث حالة السلفة
            $lockedLoan->update([
                'status'      => 'approved',
                'approved_by' => $approverId,
            ]);

            // 2. حساب قيمة القسط الشهري مع معالجة فروق الكسور في القسط الأخير
            $installmentsCount = (int) $lockedLoan->installments_count;
            $baseInstallmentAmount = round((float) $lockedLoan->amount / $installmentsCount, 2);
            $totalCalculated = round($baseInstallmentAmount * ($installmentsCount - 1), 2);
            $lastInstallmentAmount = round((float) $lockedLoan->amount - $totalCalculated, 2);

            $startDate = Carbon::parse($lockedLoan->deduction_start_date);

            // 3. توليد الأقساط
            for ($i = 0; $i < $installmentsCount; $i++) {
                $amount = ($i === $installmentsCount - 1) ? $lastInstallmentAmount : $baseInstallmentAmount;

                LoanInstallment::create([
                    'loan_id'   => $lockedLoan->id,
                    'amount'    => $amount,
                    'due_month' => $startDate->copy()->addMonthsNoOverflow($i)->format('Y-m-d'),
                    'status'    => 'pending',
                ]);
            }

            return $lockedLoan->refresh();
        });
    }

    /**
     * رفض طلب السلفة المعلق
     */
    public function rejectLoan(Loan $loan, int $approverId): Loan
    {
        return DB::transaction(function () use ($loan, $approverId): Loan {
            $lockedLoan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();

            if ($lockedLoan->status !== 'pending') {
                throw new Exception('لا يمكن رفض هذه السلفة لأنها ليست في حالة انتظار.');
            }

            $this->assertNotOwn($lockedLoan, $approverId);

            $lockedLoan->update([
                'status'      => 'rejected',
                'approved_by' => $approverId,
            ]);

            return $lockedLoan->refresh();
        });
    }

    /**
     * صرف السلفة للموظف محاسبياً (توليد وترحيل سند صرف تلقائياً من الخزينة/البنك على حساب 11403، أو الربط بسند صرف مرحّل قائم)
     */
    public function markAsPaid(Loan $loan, array|int $payload): Loan
    {
        $data = is_int($payload) ? ['voucher_id' => $payload] : $payload;

        return DB::transaction(function () use ($loan, $data): Loan {
            $lockedLoan = Loan::with(['employee.department'])
                ->whereKey($loan->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedLoan->status !== 'approved') {
                throw new Exception('يجب اعتماد السلفة إدارياً أولاً قبل صرفها للموظف.');
            }

            // المسار البديل: الربط بسند صرف مرحّل موجود مسبقاً
            if (!empty($data['voucher_id'])) {
                $voucher = Voucher::findOrFail((int) $data['voucher_id']);

                if ($voucher->type !== VoucherType::Payment) {
                    throw new Exception('السند المختار ليس سند صرف.');
                }

                if ($voucher->status !== VoucherStatus::Posted) {
                    throw new Exception('يجب أن يكون سند الصرف مرحّلاً قبل ربطه بالسلفة.');
                }

                $alreadyLinked = Loan::where('voucher_id', $voucher->id)
                    ->where('id', '!=', $lockedLoan->id)
                    ->exists();

                if ($alreadyLinked) {
                    throw new Exception("سند الصرف ({$voucher->number}) مربوط مسبقاً بسلفة أخرى.");
                }

                $lockedLoan->update([
                    'status'     => 'paid_to_employee',
                    'voucher_id' => $voucher->id,
                ]);

                return $lockedLoan->refresh();
            }

            // المسار الأساسي: إنشاء وترحيل سند صرف محاسبي تلقائياً من الخزينة أو الحساب البنكي
            $boxId = !empty($data['box_id']) ? (int) $data['box_id'] : null;
            $bankAccountId = !empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;

            if ($boxId === null && $bankAccountId === null) {
                throw new Exception('يجب اختيار خزينة أو حساب بنكي لتسجيل صرف السلفة.');
            }

            $loanAccountId = $this->accountMappingService->getAccountId('hr_employee_loans');

            $currencyId = (int) config('accounting.default_currency_id', 1);
            $branchId = null;

            if ($boxId !== null) {
                $box = Box::findOrFail($boxId);
                $currencyId = $box->currency_id ? (int) $box->currency_id : $currencyId;
                $branchId = $box->branch_id ? (int) $box->branch_id : null;
            } elseif ($bankAccountId !== null) {
                $bank = BankAccount::findOrFail($bankAccountId);
                $currencyId = $bank->currency_id ? (int) $bank->currency_id : $currencyId;
                $branchId = $bank->branch_id ? (int) $bank->branch_id : null;
            }

            $employee = $lockedLoan->employee;
            $employeeName = $employee?->full_name ?? "موظف #{$lockedLoan->employee_id}";
            $costCenterId = $employee?->department?->cost_center_id;
            $paymentDate = !empty($data['payment_date'])
                ? Carbon::parse($data['payment_date'])->format('Y-m-d')
                : now()->format('Y-m-d');

            $description = "صرف سلفة موظف - {$employeeName}" . ($lockedLoan->reason ? " ({$lockedLoan->reason})" : '');

            $voucher = $this->voucherService->createVoucher([
                'branch_id'       => $branchId,
                'type'            => VoucherType::Payment,
                'date'            => $paymentDate,
                'payee_name'      => $employeeName,
                'description'     => mb_substr($description, 0, 255),
                'box_id'          => $boxId,
                'bank_account_id' => $bankAccountId,
                'currency_id'     => $currencyId,
                'exchange_rate'   => 1.0,
                'amount'          => round((float) $lockedLoan->amount, 2),
                'details'         => [
                    [
                        'account_id'     => $loanAccountId,
                        'cost_center_id' => $costCenterId,
                        'amount'         => round((float) $lockedLoan->amount, 2),
                        'description'    => "صرف سلفة #{$lockedLoan->id} - {$employeeName}",
                        'party_type'     => Employee::class,
                        'party_id'       => (string) $lockedLoan->employee_id,
                        'reference_type' => Loan::class,
                        'reference_id'   => (int) $lockedLoan->id,
                    ],
                ],
            ]);

            $this->voucherService->postVoucher($voucher);

            $lockedLoan->update([
                'status'     => 'paid_to_employee',
                'voucher_id' => $voucher->id,
            ]);

            return $lockedLoan->refresh();
        });
    }
}
