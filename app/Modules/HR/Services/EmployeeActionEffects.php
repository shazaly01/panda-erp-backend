<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Models\User;
use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\EmployeeActionType;
use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\ContractSalaryRule;
use App\Modules\HR\Models\CustodyHolding;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Models\LoanInstallment;
use App\Modules\HR\Models\PayrollInput;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Models\SalaryRule;
use App\Modules\HR\Support\PayPeriodCalendar;
use Exception;
use Illuminate\Validation\ValidationException;

/**
 * ما يغيّره القرار الوظيفي في ملف الموظف وعقده وراتبه وفريقه وحسابه، وإرجاعه كما كان عند الإلغاء.
 * كل ما تغيّر خارج ملف الموظف يُحفظ أصله في undo. تُستدعى داخل معاملة قاعدة البيانات من EmployeeActionService.
 */
class EmployeeActionEffects
{
    public const GRATUITY_RULE = 'END_OF_SERVICE';

    public function __construct(
        private readonly PayrollService $payrollService
    ) {}

    /**
     * الراتب الجديد يبدأ من بداية فترة راتب لم تُعتمد بعد، وعلى نفس العقد الذي بُني عليه القرار
     */
    public function assertSalaryCanStart(EmployeeAction $action, Employee $employee): void
    {
        $contract = $employee->currentContract()->first();

        if ($contract === null || $contract->pay_group_id === null) {
            throw ValidationException::withMessages(['to_salary' => ['لا يوجد للموظف عقد نشط بمجموعة دفع. أنشئ عقده أولاً من شاشة العقود.']]);
        }

        if ($action->from_contract_id !== null && $contract->id !== $action->from_contract_id) {
            throw ValidationException::withMessages(['action' => ['تغيّر عقد الموظف بعد تسجيل القرار. ألغِ القرار وسجّله من جديد.']]);
        }

        $date = $action->effective_date->toDateString();

        if ($contract->end_date !== null && $contract->end_date->toDateString() < $date) {
            throw ValidationException::withMessages(['effective_date' => ["عقد الموظف ينتهي في {$contract->end_date->toDateString()}. جدّده أولاً من شاشة العقود."]]);
        }

        if (! in_array($date, (new PayPeriodCalendar((int) $contract->pay_group_id))->salaryStartsFor($contract), true)) {
            throw ValidationException::withMessages(['effective_date' => ['الراتب الجديد يبدأ من أول يوم في فترة راتب لم يُعتمد راتبها بعد. اختر من التواريخ المتاحة.']]);
        }
    }

    /**
     * ما يلزم آخر راتب، ويُطبق عند اعتماد إنهاء الخدمة لا بعد خروجه: نهاية العقد والمكافأة وباقي السلف
     */
    public function prepareLastPay(EmployeeAction $action, Employee $employee): void
    {
        $lastDay = $action->effective_date->toDateString();
        $contract = $employee->currentContract()->first();
        $undo = $action->undo ?? [];

        if ($contract !== null) {
            if ($action->disciplinary_action_id === null && $contract->start_date->toDateString() > $lastDay) {
                throw ValidationException::withMessages(['effective_date' => ["آخر يوم عمل قبل بداية عقده ({$contract->start_date->toDateString()})."]]);
            }

            $undo['contract'] = ['id' => $contract->id, 'end_date' => $contract->end_date?->toDateString()];

            // العقد المنتهي قبل آخر يوم عمل لا يُمدد من هنا
            if ($contract->end_date === null || $contract->end_date->toDateString() > $lastDay) {
                $contract->update(['end_date' => $lastDay]);
            }
        }

        $action->fill(['from_contract_id' => $contract?->id, 'from_salary' => $contract?->basic_salary]);
        $payDay = $contract?->end_date->toDateString() ?? $lastDay;

        if ((float) $action->gratuity_amount > 0) {
            $action->payroll_input_id = $this->createGratuity($action, $contract, $payDay)->id;
        }

        if ($action->deducts_loans) {
            $undo['installments'] = $this->collectLoans($employee, $payDay);
        }

        $action->fill(['undo' => $undo ?: null])->save();

        if (! empty($undo['installments'])) {
            $this->assertLastPayCoversLoans($employee, $contract, $payDay);
        }
    }

    /**
     * تنفيذ القرار في موعده
     */
    public function apply(EmployeeAction $action, Employee $employee): void
    {
        $this->rememberSituation($action, $employee);

        if ($action->type === EmployeeActionType::Termination) {
            $this->applyExit($action, $employee);
        } else {
            $this->applySalary($action, $employee);
        }

        $employee->update([
            'department_id' => $action->to_department_id,
            'position_id'   => $action->to_position_id,
            'manager_id'    => $action->to_manager_id,
            'status'        => $action->to_status,
        ]);

        $this->applyTeam($action, $employee);
        $this->applyAccount($action, $employee);
    }

    /**
     * إرجاع كل ما غيّره القرار، سواء نُفذ أو كان معتمداً ينتظر موعده
     */
    public function revert(EmployeeAction $action, Employee $employee): void
    {
        $this->assertPayrollAllowsRevert($action, $employee);

        $executed = $action->status === EmployeeActionStatus::Executed;
        $undo = $action->undo ?? [];

        if ($executed) {
            $this->revertContracts($action, $employee);

            foreach (['department_id', 'position_id', 'manager_id', 'status'] as $field) {
                // ما عُدّل في الملف بعد القرار يبقى كما هو
                if ($employee->{$field} === $action->{"to_{$field}"}) {
                    $employee->{$field} = $action->{"from_{$field}"};
                }
            }

            $employee->save();
        }

        if (isset($undo['contract'])) {
            Contract::query()->whereKey($undo['contract']['id'])->first()?->update(
                ['end_date' => $undo['contract']['end_date']] + ($executed ? ['is_active' => true] : [])
            );
        }

        $action->payrollInput?->delete();

        foreach ($undo['installments'] ?? [] as $id => $dueMonth) {
            LoanInstallment::query()->whereKey($id)->where('status', 'pending')->update(['due_month' => $dueMonth]);
        }

        if (! empty($undo['departments'])) {
            $employee->supervisedDepartments()->syncWithoutDetaching($undo['departments']);
        }

        if (! empty($undo['subordinates'])) {
            Employee::withInterns()->whereIn('id', $undo['subordinates'])
                ->where('manager_id', $action->team_manager_id)
                ->update(['manager_id' => $employee->id]);
        }

        if (isset($undo['account'])) {
            $user = User::query()->find($undo['account']['id']);

            if ($user !== null) {
                $this->setAccountStatus($user, $undo['account']['status']);
            }
        }
    }

    private function createGratuity(EmployeeAction $action, ?Contract $contract, string $payDay): PayrollInput
    {
        if ($contract === null) {
            throw ValidationException::withMessages(['gratuity_amount' => ['لا يوجد للموظف عقد نشط تُصرف المكافأة مع راتبه. اصرفها بسند صرف.']]);
        }

        $rule = SalaryRule::query()->where('code', self::GRATUITY_RULE)->where('is_active', true)->first();

        if ($rule === null) {
            throw ValidationException::withMessages(['gratuity_amount' => ['بند «مكافأة نهاية الخدمة» غير موجود أو موقوف في قواعد الرواتب.']]);
        }

        return PayrollInput::create([
            'employee_id'    => $action->employee_id,
            'salary_rule_id' => $rule->id,
            'type'           => 'allowance',
            'amount'         => $action->gratuity_amount,
            'date'           => $payDay,
            'reason'         => "مكافأة نهاية الخدمة - القرار {$action->number}",
            'created_by'     => $action->approved_by,
        ]);
    }

    /**
     * تقديم الأقساط الباقية إلى آخر راتب
     *
     * @return array<int, string> معرّف القسط => تاريخ استحقاقه الأصلي
     */
    private function collectLoans(Employee $employee, string $payDay): array
    {
        $installments = LoanInstallment::query()
            ->where('status', 'pending')
            ->where('due_month', '>', $payDay)
            ->whereHas('loan', fn ($loan) => $loan->where('employee_id', $employee->id)->where('status', 'paid_to_employee'))
            ->get();

        $original = $installments->mapWithKeys(fn (LoanInstallment $installment): array => [
            $installment->id => $installment->due_month->toDateString(),
        ])->all();

        LoanInstallment::query()->whereKey(array_keys($original))->update(['due_month' => $payDay]);

        return $original;
    }

    private function assertLastPayCoversLoans(Employee $employee, ?Contract $contract, string $payDay): void
    {
        if ($contract?->pay_group_id === null) {
            throw ValidationException::withMessages(['deducts_loans' => ['لا يوجد للموظف عقد نشط تُخصم السلف من راتبه.']]);
        }

        $period = (new PayPeriodCalendar((int) $contract->pay_group_id))->periodContaining($payDay);

        // الفترة لم تُولد بعد: المسير نفسه يرفض الصافي السالب عند اعتماده
        if ($period === null) {
            return;
        }

        $batchId = Payslip::query()
            ->where('employee_id', $employee->id)
            ->whereHas('batch', fn ($batch) => $batch->where('status', 'posted')
                ->where('pay_period_id', $period->id)
                ->where('run_type', PayrollRunType::Regular->value))
            ->value('payroll_batch_id');

        try {
            $payslip = $this->payrollService->previewPayslip(
                Employee::query()->findOrFail($employee->id),
                $period,
                PayrollRunType::Regular,
                $batchId === null ? null : (int) $batchId,
            );
        } catch (Exception $e) {
            throw ValidationException::withMessages(['deducts_loans' => [$e->getMessage()]]);
        }

        $net = (float) $payslip['totals']['net_salary'];

        if ($net < 0) {
            $missing = number_format(abs($net), 2);

            throw ValidationException::withMessages(['deducts_loans' => [
                "باقي السلف أكبر من آخر راتب بمقدار {$missing}. اترك خصم السلف وحصّلها منه نقداً.",
            ]]);
        }
    }

    /**
     * تثبيت الوضع يوم التنفيذ. ما لم يطلب القرار تغييره يبقى على ما هو عليه الآن، ولو عُدّل بعد تسجيل القرار.
     */
    private function rememberSituation(EmployeeAction $action, Employee $employee): void
    {
        foreach (['department_id', 'position_id', 'manager_id', 'status'] as $field) {
            if ($action->{"to_{$field}"} === $action->{"from_{$field}"}) {
                $action->{"to_{$field}"} = $employee->{$field};
            }

            $action->{"from_{$field}"} = $employee->{$field};
        }
    }

    private function applyExit(EmployeeAction $action, Employee $employee): void
    {
        $held = (int) CustodyHolding::heldBy($employee->id)->sum('quantity');

        // الفصل التأديبي يُنفذ فوراً، وتبقى العهدة مسجلة عليه
        if ($held > 0 && $action->disciplinary_action_id === null) {
            throw ValidationException::withMessages(['action' => [
                "عند الموظف عهدة لم تُستلم (عدد {$held}). استلمها من شاشة العهد، تبويب «عهد موظف»، وبعدها يكتمل إنهاء الخدمة.",
            ]]);
        }

        $contract = $employee->currentContract()->first();

        if ($contract?->id !== $action->from_contract_id) {
            throw ValidationException::withMessages(['action' => ['تغيّر عقد الموظف بعد اعتماد القرار. ألغِ القرار وسجّله من جديد.']]);
        }

        $contract?->update(['is_active' => false]);
    }

    /**
     * الراتب الجديد عقد جديد بنفس شروط القديم، فتبقى الفترات السابقة على راتبها
     */
    private function applySalary(EmployeeAction $action, Employee $employee): void
    {
        $contract = $employee->currentContract()->first();
        $action->from_salary = $contract?->basic_salary;

        if ($action->to_salary === null) {
            $action->from_contract_id = $contract?->id;

            return;
        }

        $this->assertSalaryCanStart($action, $employee);

        $action->undo = ['contract' => ['id' => $contract->id, 'end_date' => $contract->end_date?->toDateString()]] + ($action->undo ?? []);

        $raised = $contract->replicate(['attachment_path'])->fill([
            'basic_salary' => $action->to_salary,
            'start_date'   => $action->effective_date->toDateString(),
        ]);

        $contract->update(['is_active' => false, 'end_date' => $action->effective_date->copy()->subDay()->toDateString()]);
        $raised->save();

        $contract->customSalaryRules()->get()->each(
            fn (ContractSalaryRule $rule) => $raised->customSalaryRules()->save($rule->replicate())
        );

        $action->to_contract_id = $raised->id;
    }

    private function applyTeam(EmployeeAction $action, Employee $employee): void
    {
        $undo = $action->undo ?? [];

        if ($action->ends_supervision) {
            $undo['departments'] = $employee->supervisedDepartments()->pluck('departments.id')->all();
            $employee->supervisedDepartments()->detach();
        }

        if ($action->team_manager_id !== null) {
            $subordinates = Employee::withInterns()->where('manager_id', $employee->id)->where('id', '!=', $action->team_manager_id);
            $undo['subordinates'] = $subordinates->pluck('id')->all();
            Employee::withInterns()->whereIn('id', $undo['subordinates'])->update(['manager_id' => $action->team_manager_id]);
        }

        $action->undo = $undo ?: null;
    }

    private function applyAccount(EmployeeAction $action, Employee $employee): void
    {
        $user = $action->switches_account ? $employee->user : null;

        if ($user === null || $user->hasRole('Super Admin')) {
            return;
        }

        $action->undo = ['account' => ['id' => $user->id, 'status' => $user->status]] + ($action->undo ?? []);
        $this->setAccountStatus($user, $action->type === EmployeeActionType::Termination ? 'suspended' : 'active');
    }

    private function setAccountStatus(User $user, string $status): void
    {
        $user->update(['status' => $status]);

        if ($status !== 'active') {
            $user->tokens()->delete();
        }
    }

    /**
     * الراتب المعتمد بُني على هذا القرار، فلا يُلغى القرار من تحته
     */
    private function assertPayrollAllowsRevert(EmployeeAction $action, Employee $employee): void
    {
        $changesPay = $action->to_contract_id !== null
            || ($action->type === EmployeeActionType::Termination && $action->from_contract_id !== null);

        if (! $changesPay || $action->status === EmployeeActionStatus::Pending) {
            return;
        }

        $paid = Payslip::query()
            ->where('employee_id', $employee->id)
            ->where('created_at', '>=', $action->approved_at)
            ->whereHas('batch', fn ($batch) => $batch->where('status', 'posted')
                ->whereHas('payPeriod', fn ($period) => $period->where('end_date', '>', $action->effective_date->toDateString())))
            ->exists();

        $installmentIds = array_keys($action->undo['installments'] ?? []);

        if (
            $paid
            || $action->payrollInput?->is_processed
            || LoanInstallment::query()->whereKey($installmentIds)->where('status', 'deducted')->exists()
        ) {
            throw ValidationException::withMessages(['action' => [
                'اعتُمد راتب الموظف على أساس هذا القرار. تراجع عن مسير الرواتب أولاً، أو سجّل قراراً جديداً بدل إلغائه.',
            ]]);
        }
    }

    private function revertContracts(EmployeeAction $action, Employee $employee): void
    {
        $current = $employee->currentContract()->first();

        // ترقية براتب: العقد الذي أنشأته. إنهاء خدمة أو إعادة: لا عقد نشط بعدها
        $expected = $action->type === EmployeeActionType::Termination || $action->type === EmployeeActionType::Reinstatement
            ? null
            : ($action->to_contract_id ?? $current?->id);

        if ($current?->id !== $expected) {
            throw ValidationException::withMessages(['action' => ['أُنشئ للموظف عقد بعد هذا القرار، فلا يمكن إلغاؤه. سجّل قراراً جديداً بدل ذلك.']]);
        }

        if ($action->to_contract_id !== null) {
            $current->update(['is_active' => false]);
            $current->delete();
        }
    }
}
