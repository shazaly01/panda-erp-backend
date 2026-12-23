<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PARTNER = 'App\\Modules\\Core\\Models\\Partner';
    private const EMPLOYEE = 'App\\Modules\\HR\\Models\\Employee';

    /**
     * تعبئة الطرف المساعد في سطور القيود القديمة على الحسابات الرئيسية دون المساس بأي مبلغ:
     * 1. قيود فواتير ومردودات المبيعات والمشتريات: الطرف = شريك المستند (ربط دقيق عبر مرجع القيد).
     * 2. قيود مسيرات الرواتب: يُفرَد سطر استقطاع السلف المجمّع لكل موظف فقط إذا طابق مجموع أقساطه
     *    المستقطعة في المسير قيمة السطر تماماً؛ وإلا يبقى السطر "غير موزّع" ويظهر في التقرير.
     * ما يتعذر ربطه يُسجَّل في السجل (laravel.log) ويظهر في كشف الحساب الرئيسي كرصيد غير موزّع.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('accounts', 'subledger_type')) {
            return;
        }

        $receivableIds = $this->accountIds('receivable');
        $payableIds = $this->accountIds('payable');
        $employeeIds = $this->accountIds('employee_advance');

        DB::transaction(function () use ($receivableIds, $payableIds, $employeeIds): void {
            $this->fillFromDocument('App\\Modules\\Sales\\Models\\SalesInvoice', 'sales_invoices', 'partner_id', $receivableIds);
            $this->fillFromDocument('App\\Modules\\Sales\\Models\\SalesReturn', 'sales_returns', 'partner_id', $receivableIds);
            $this->fillFromDocument('App\\Modules\\Purchasing\\Models\\PurchaseBill', 'purchasing_bills', 'supplier_id', $payableIds);
            $this->fillFromDocument('App\\Modules\\Purchasing\\Models\\PurchaseReturn', 'purchasing_returns', 'supplier_id', $payableIds);

            $this->splitPayrollLoanDeductions($employeeIds);
        });

        $this->reportUnassigned(array_merge($receivableIds, $payableIds, $employeeIds));
    }

    /**
     * عملية بيانات إضافية: الأطراف المعبأة صحيحة محاسبياً ولا يوجد ما يُتراجع عنه
     */
    public function down(): void
    {
        //
    }

    /**
     * @return array<int, int>
     */
    protected function accountIds(string $role): array
    {
        return DB::table('accounts')->where('subledger_type', $role)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    protected function fillFromDocument(string $referenceType, string $table, string $partnerColumn, array $accountIds): void
    {
        if (empty($accountIds) || !Schema::hasTable($table)) {
            return;
        }

        DB::table('journal_entry_details')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_entry_id')
            ->join($table, "{$table}.id", '=', 'journal_entries.reference_id')
            ->where('journal_entries.reference_type', $referenceType)
            ->whereIn('journal_entry_details.account_id', $accountIds)
            ->whereNull('journal_entry_details.party_type')
            ->whereNotNull("{$table}.{$partnerColumn}")
            ->update([
                'journal_entry_details.party_type' => self::PARTNER,
                'journal_entry_details.party_id'   => DB::raw("{$table}.{$partnerColumn}"),
            ]);
    }

    protected function splitPayrollLoanDeductions(array $employeeAccountIds): void
    {
        if (empty($employeeAccountIds) || !Schema::hasTable('hr_loan_installments')) {
            return;
        }

        $lines = DB::table('journal_entry_details')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_details.journal_entry_id')
            ->where('journal_entries.reference_type', 'App\\Modules\\HR\\Models\\PayrollBatch')
            ->whereIn('journal_entry_details.account_id', $employeeAccountIds)
            ->whereNull('journal_entry_details.party_type')
            ->where('journal_entry_details.credit', '>', 0)
            ->select('journal_entry_details.*', 'journal_entries.reference_id as batch_id')
            ->get();

        foreach ($lines as $line) {
            $perEmployee = DB::table('hr_loan_installments')
                ->join('hr_loans', 'hr_loans.id', '=', 'hr_loan_installments.loan_id')
                ->where('hr_loan_installments.payroll_batch_id', $line->batch_id)
                ->where('hr_loan_installments.status', 'deducted')
                ->whereNull('hr_loan_installments.deleted_at')
                ->groupBy('hr_loans.employee_id')
                ->selectRaw('hr_loans.employee_id, ROUND(SUM(hr_loan_installments.amount), 2) as total')
                ->pluck('total', 'employee_id');

            $sum = round((float) $perEmployee->sum(), 2);

            // التقسيم فقط عند التطابق التام، حتى لا يتغير رصيد الحساب ولا يُنسب مبلغ لموظف بالتخمين
            if ($perEmployee->isEmpty() || abs($sum - round((float) $line->credit, 2)) > 0.009) {
                continue;
            }

            $rows = [];
            foreach ($perEmployee as $employeeId => $amount) {
                $rows[] = [
                    'journal_entry_id' => $line->journal_entry_id,
                    'account_id'       => $line->account_id,
                    'cost_center_id'   => $line->cost_center_id,
                    'party_type'       => self::EMPLOYEE,
                    'party_id'         => $employeeId,
                    'debit'            => 0,
                    'credit'           => (float) $amount,
                    'description'      => $line->description,
                    'created_at'       => $line->created_at,
                    'updated_at'       => now(),
                ];
            }

            DB::table('journal_entry_details')->where('id', $line->id)->delete();
            DB::table('journal_entry_details')->insert($rows);
        }
    }

    protected function reportUnassigned(array $accountIds): void
    {
        if (empty($accountIds)) {
            return;
        }

        $unassigned = DB::table('journal_entry_details')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_details.account_id')
            ->whereIn('journal_entry_details.account_id', $accountIds)
            ->whereNull('journal_entry_details.party_type')
            ->groupBy('accounts.code', 'accounts.name')
            ->selectRaw('accounts.code, accounts.name, COUNT(*) as lines_count, SUM(journal_entry_details.debit - journal_entry_details.credit) as net')
            ->get();

        foreach ($unassigned as $row) {
            Log::warning("الدفتر المساعد: سطور غير موزعة على أطراف في الحساب [{$row->code} - {$row->name}]: {$row->lines_count} سطر بصافي ({$row->net}). تظهر في كشف الحساب الرئيسي كرصيد غير موزّع.");
        }
    }
};
