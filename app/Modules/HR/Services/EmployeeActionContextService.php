<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Models\User;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\CustodyHolding;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Models\LeaveBalance;
use App\Modules\HR\Models\LoanInstallment;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Support\PayPeriodCalendar;

/**
 * ما تحتاجه شاشة القرار عن الموظف: وضعه الحالي، وما يرتبط به قبل خروجه
 */
class EmployeeActionContextService
{
    /**
     * @return array<string, mixed>
     */
    public function for(Employee $employee, User $user): array
    {
        $employee->load(['department', 'position', 'manager', 'currentContract', 'user', 'supervisedDepartments']);
        $contract = $employee->currentContract;
        $open = $employee->actions()->open()->first();
        $seesSalary = $user->can('viewAny', Contract::class);

        return [
            'employee' => [
                'id'              => $employee->id,
                'name'            => $employee->full_name,
                'employee_number' => $employee->employee_number,
                'status_label'    => $employee->status?->label(),
                'has_left'        => (bool) $employee->status?->hasLeft(),
                'join_date'       => $employee->join_date?->toDateString(),
                'department'      => $employee->department?->only(['id', 'name']),
                'position'        => $employee->position?->only(['id', 'name', 'level']),
                'manager'         => $employee->manager === null ? null : ['id' => $employee->manager->id, 'name' => $employee->manager->full_name],
                'salary'          => $seesSalary && $contract !== null ? (float) $contract->basic_salary : null,
            ],
            'open_action'   => $open === null ? null : [
                'id'           => $open->id,
                'number'       => $open->number,
                'type_label'   => $open->type->label(),
                'status_label' => $open->status->label(),
            ],
            'can_approve'   => $user->can('approve', EmployeeAction::class) && $employee->user_id !== $user->id,
            'can_set_salary' => $contract?->pay_group_id !== null && $user->can('create', Contract::class),
            'salary_starts' => $contract?->pay_group_id !== null
                ? (new PayPeriodCalendar((int) $contract->pay_group_id))->salaryStartsFor($contract)
                : [],
            'contract_end'  => $contract?->end_date?->toDateString(),
            'has_contract'  => $contract !== null,
            // إذا كان آخر يوم عمل قبله فالراتب المعتمد يحتاج إعادة حفظ المسير
            'paid_until'    => PayPeriodCalendar::lastPaidDay($employee->id),
            'supervised_departments' => $employee->supervisedDepartments->pluck('name'),
            'subordinates_count'     => Employee::withInterns()->where('manager_id', $employee->id)->count(),
            'account'       => $employee->user === null || $employee->user->hasRole('Super Admin') ? null : [
                'username' => $employee->user->username,
                'status'   => $employee->user->status,
            ],
            'dues'          => $employee->status?->hasLeft() ? null : $this->dues($employee, $seesSalary),
        ];
    }

    /**
     * ما على الموظف وما له قبل خروجه
     *
     * @return array<string, mixed>
     */
    private function dues(Employee $employee, bool $seesSalary): array
    {
        return [
            'custodies' => (int) CustodyHolding::heldBy($employee->id)->sum('quantity'),
            'loans'     => $seesSalary ? round((float) LoanInstallment::query()
                ->where('status', 'pending')
                ->whereHas('loan', fn ($loan) => $loan->where('employee_id', $employee->id)->where('status', 'paid_to_employee'))
                ->sum('amount'), 2) : null,
            'unpaid_salaries' => $seesSalary ? round((float) Payslip::query()
                ->where('employee_id', $employee->id)
                ->whereHas('batch', fn ($batch) => $batch->where('status', 'posted'))
                ->sum('remaining_amount'), 2) : null,
            'leaves' => LeaveBalance::query()
                ->with('leaveType')
                ->where('employee_id', $employee->id)
                ->where('year', today()->year)
                ->where('balance', '>', 0)
                ->get()
                ->map(fn (LeaveBalance $balance): array => [
                    'name' => $balance->leaveType?->name,
                    'days' => (float) $balance->balance,
                ]),
        ];
    }
}
