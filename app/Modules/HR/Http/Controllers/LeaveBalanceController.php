<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Http\Requests\Leave\UpdateLeaveBalanceRequest;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\LeaveType;
use App\Modules\HR\Services\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveBalanceController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $balances) {}

    /**
     * أرصدة الموظفين في سنة
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAll', LeaveRequest::class);

        $year = $request->integer('year') ?: today()->year;
        $search = trim((string) $request->input('search'));

        $employees = Employee::query()
            ->with('department:id,name')
            ->whereNotIn('status', EmployeeStatus::LEFT)
            ->when($request->filled('employee_id'), fn ($query) => $query->whereKey($request->integer('employee_id')))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('full_name', 'like', "%{$search}%")
                ->orWhere('employee_number', 'like', "%{$search}%")))
            ->orderBy('full_name')
            ->paginate(20);

        $balances = $this->balances->forEmployees($employees->pluck('id')->all(), $year);

        return response()->json($employees->through(fn (Employee $employee): array => [
            'employee_id'     => $employee->id,
            'employee_name'   => $employee->full_name,
            'employee_number' => $employee->employee_number,
            'department_name' => $employee->department?->name,
            'balances'        => $balances[$employee->id],
        ]));
    }

    public function update(UpdateLeaveBalanceRequest $request): JsonResponse
    {
        $this->authorize('create', LeaveType::class);

        $data = $request->validated();

        $this->balances->setRemaining(
            (int) $data['employee_id'],
            LeaveType::query()->findOrFail($data['leave_type_id']),
            (int) $data['year'],
            (float) $data['remaining'],
        );

        return response()->json([
            'message' => 'تم تعديل الرصيد.',
            'data'    => $this->balances->forEmployee((int) $data['employee_id'], (int) $data['year']),
        ]);
    }
}
