<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Resources\LeaveRequestResource;
use App\Modules\HR\Http\Resources\LeaveTypeResource;
use App\Modules\HR\Http\Resources\LoanResource;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\LeaveType;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Services\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * شاشة «طلباتي»: ما يخص الموظف صاحب الحساب وحده، ولو كان يرى طلبات الجميع في شاشات الإدارة
 */
class MyRequestsController extends Controller
{
    private const LATEST = 50;

    public function __invoke(Request $request, LeaveBalanceService $balances): JsonResponse
    {
        $user = $request->user();
        $asksLeave = $user->can('hr.leaves.request');
        $asksLoan = $user->can('hr.loans.request');
        abort_unless($asksLeave || $asksLoan, 403);

        $employee = $user->employee;

        return response()->json(['data' => [
            'employee_name' => $employee?->full_name,
            'can_request'   => ['leaves' => $asksLeave, 'loans' => $asksLoan],
            'leave_types'   => $asksLeave ? LeaveTypeResource::collection(LeaveType::query()->orderBy('id')->get()) : [],
            'balances'      => $asksLeave && $employee !== null ? $balances->forEmployee($employee->id, today()->year) : [],
            'leaves'        => $asksLeave && $employee !== null ? LeaveRequestResource::collection(
                LeaveRequest::query()
                    ->with(['leaveType', 'approver'])
                    ->where('employee_id', $employee->id)
                    ->latest('id')
                    ->limit(self::LATEST)
                    ->get()
            ) : [],
            'loans'         => $asksLoan && $employee !== null ? LoanResource::collection(
                Loan::query()
                    ->with(['approver:id,full_name,username', 'installments'])
                    ->where('employee_id', $employee->id)
                    ->latest('id')
                    ->limit(self::LATEST)
                    ->get()
            ) : [],
        ]]);
    }
}
