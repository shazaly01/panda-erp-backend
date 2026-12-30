<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Models\User;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Support\LeaveDays;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * دورة الإجازة: طلب، ثم اعتماد أو رفض، ثم إلغاء أو عودة مبكرة.
 *
 * شروط الحالة هنا لا في السياسة، فتسري على كل المستخدمين مهما كانت صلاحياتهم.
 */
class LeaveService
{
    private const MAX_DAYS = 366;

    public function __construct(
        private readonly LeaveBalanceService $balances,
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function submit(Employee $employee, array $data): LeaveRequest
    {
        return DB::transaction(function () use ($employee, $data): LeaveRequest {
            $this->lockEmployee($employee->id);

            return $this->saveRequest(new LeaveRequest(['employee_id' => $employee->id]), $data);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(LeaveRequest $request, array $data): LeaveRequest
    {
        return DB::transaction(fn (): LeaveRequest => $this->saveRequest(
            $this->lock($request, 'pending', 'لا يُعدّل الطلب بعد اتخاذ القرار فيه.'),
            $data,
        ));
    }

    public function withdraw(LeaveRequest $request): void
    {
        DB::transaction(fn () => $this->lock($request, 'pending', 'لا يُسحب الطلب بعد اتخاذ القرار فيه.')->delete());
    }

    /**
     * ما يراه المعتمد قبل قراره
     *
     * @return array<string, mixed>
     */
    public function review(LeaveRequest $request, User $user): array
    {
        $days = LeaveDays::perYear($request->start_date, $request->end_date);
        $absences = $this->logs($request, $request->start_date, 'absent')->orderBy('date')->pluck('date');

        return [
            'balances' => ! $request->leaveType->is_paid ? [] : collect($days)->map(function (int $count, int $year) use ($request): array {
                $remaining = $this->balances->forEmployee($request->employee_id, $year)
                    ->firstWhere('leave_type_id', $request->leave_type_id)['remaining'];

                return ['year' => $year, 'before' => $remaining, 'days' => $count, 'after' => $remaining - $count];
            })->values()->all(),
            'absences'   => $absences->map(fn ($date): string => Carbon::parse($date)->toDateString())->all(),
            'attended'   => AttendanceLog::query()
                ->where('employee_id', $request->employee_id)
                ->whereBetween('date', [$request->start_date->toDateString(), $request->end_date->toDateString()])
                ->whereNotNull('check_in')
                ->orderBy('date')
                ->pluck('date')
                ->map(fn ($date): string => Carbon::parse($date)->toDateString())
                ->all(),
            'colleagues' => $this->colleaguesAway($request),
            'payroll'    => $this->postedPayrollNotice($request, $request->start_date, $absences->isNotEmpty()),
            'is_own'     => $this->isOwn($request, $user),
            'problems'   => $this->approvalProblems($request, $user),
        ];
    }

    /**
     * الاعتماد يخصم الرصيد، ويحوّل الغياب المسجل في أيام الإجازة إلى إجازة ويلغي جزاءه التلقائي
     */
    public function approve(LeaveRequest $request, User $user, bool $payrollConfirmed = false): LeaveRequest
    {
        return DB::transaction(function () use ($request, $user, $payrollConfirmed): LeaveRequest {
            $locked = $this->lock($request, 'pending', 'اتُّخذ قرار في هذا الطلب من قبل.');

            $problems = $this->approvalProblems($locked, $user);
            if ($problems !== []) {
                throw ValidationException::withMessages(['leave' => $problems]);
            }

            $this->assertPayrollConfirmed($locked, $locked->start_date, 'absent', $payrollConfirmed);
            $this->balances->take($locked, LeaveDays::perYear($locked->start_date, $locked->end_date));
            $locked->update(['status' => 'approved', 'approved_by' => $user->id]);
            $this->refreshAttendance($locked, $locked->start_date, $locked->end_date, 'absent');

            return $locked;
        });
    }

    public function reject(LeaveRequest $request, User $user, string $reason): LeaveRequest
    {
        return DB::transaction(function () use ($request, $user, $reason): LeaveRequest {
            $locked = $this->lock($request, 'pending', 'اتُّخذ قرار في هذا الطلب من قبل.');
            $this->assertNotOwn($locked, $user);

            $locked->update(['status' => 'rejected', 'approved_by' => $user->id, 'decision_note' => $reason]);

            return $locked;
        });
    }

    /**
     * إلغاء إجازة معتمدة لم يأخذها الموظف: تعود كل أيامها إلى الرصيد
     */
    public function cancel(LeaveRequest $request, User $user, string $reason, bool $payrollConfirmed = false): LeaveRequest
    {
        return DB::transaction(function () use ($request, $user, $reason, $payrollConfirmed): LeaveRequest {
            $locked = $this->lock($request, 'approved', 'الإلغاء للإجازة المعتمدة فقط.');
            $this->assertNotOwn($locked, $user);
            $this->assertPayrollConfirmed($locked, $locked->start_date, 'on_leave', $payrollConfirmed);

            $this->balances->giveBack($locked, LeaveDays::perYear($locked->start_date, $locked->end_date));
            $locked->update(['status' => 'cancelled', 'approved_by' => $user->id, 'decision_note' => $reason]);
            $this->refreshAttendance($locked, $locked->start_date, $locked->end_date, 'on_leave');

            return $locked;
        });
    }

    /**
     * عودة مبكرة: تنتهي الإجازة في آخر يوم أخذه الموظف، ويعود الباقي إلى الرصيد
     */
    public function returnEarly(LeaveRequest $request, User $user, Carbon $lastDay, bool $payrollConfirmed = false): LeaveRequest
    {
        return DB::transaction(function () use ($request, $user, $lastDay, $payrollConfirmed): LeaveRequest {
            $locked = $this->lock($request, 'approved', 'العودة المبكرة للإجازة المعتمدة فقط.');
            $this->assertNotOwn($locked, $user);

            if ($lastDay->lt($locked->start_date) || $lastDay->gte($locked->end_date)) {
                throw ValidationException::withMessages(['last_day' => [
                    'آخر يوم إجازة يكون من ' . $locked->start_date->toDateString() . ' إلى ما قبل ' . $locked->end_date->toDateString() . '.',
                ]]);
            }

            $firstReturned = $lastDay->copy()->addDay();
            $plannedEnd = $locked->end_date->copy();
            $this->assertPayrollConfirmed($locked, $firstReturned, 'on_leave', $payrollConfirmed);

            $this->balances->giveBack($locked, LeaveDays::perYear($firstReturned, $plannedEnd));
            $locked->update([
                'end_date'      => $lastDay->toDateString(),
                'total_days'    => LeaveDays::count($locked->start_date, $lastDay),
                'decision_note' => "عودة مبكرة. كانت الإجازة حتى {$plannedEnd->toDateString()}.",
            ]);
            $this->refreshAttendance($locked, $firstReturned, $plannedEnd, 'on_leave');

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveRequest(LeaveRequest $request, array $data): LeaveRequest
    {
        $request->fill($data);
        $request->unsetRelation('leaveType');

        $days = LeaveDays::count($request->start_date, $request->end_date);
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['end_date' => ['راجع تاريخي البداية والنهاية: مدة الإجازة من يوم إلى سنة.']]);
        }

        $problem = $this->leftProblem($request->employee)
            ?? $this->overlapProblem($request, ['pending', 'approved'])
            ?? $this->balances->shortage($request, LeaveDays::perYear($request->start_date, $request->end_date), true);

        if ($problem !== null) {
            throw ValidationException::withMessages(['leave' => [$problem]]);
        }

        $request->total_days = $days;
        $request->save();

        return $request->refresh();
    }

    /**
     * @return array<int, string>
     */
    private function approvalProblems(LeaveRequest $request, User $user): array
    {
        return array_values(array_filter([
            $this->isOwn($request, $user) ? 'هذا طلبك أنت، فيعتمده شخص آخر.' : null,
            $this->leftProblem($request->employee),
            $this->overlapProblem($request, ['approved']),
            $this->balances->shortage($request, LeaveDays::perYear($request->start_date, $request->end_date), false),
        ]));
    }

    private function leftProblem(?Employee $employee): ?string
    {
        return $employee === null || $employee->status?->hasLeft() ? 'الموظف ترك العمل.' : null;
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function overlapProblem(LeaveRequest $request, array $statuses): ?string
    {
        $other = LeaveRequest::query()
            ->where('employee_id', $request->employee_id)
            ->whereIn('status', $statuses)
            ->where('start_date', '<=', $request->end_date->toDateString())
            ->where('end_date', '>=', $request->start_date->toDateString())
            ->when($request->exists, fn (Builder $query) => $query->whereKeyNot($request->id))
            ->first();

        return $other === null
            ? null
            : "للموظف إجازة أخرى في هذه الأيام: من {$other->start_date->toDateString()} إلى {$other->end_date->toDateString()}.";
    }

    private function isOwn(LeaveRequest $request, User $user): bool
    {
        return $request->employee?->user_id !== null && $request->employee->user_id === $user->id;
    }

    private function assertNotOwn(LeaveRequest $request, User $user): void
    {
        if ($this->isOwn($request, $user)) {
            throw ValidationException::withMessages(['leave' => ['هذا طلبك أنت، فيقرر فيه شخص آخر.']]);
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function colleaguesAway(LeaveRequest $request): array
    {
        $departmentId = $request->employee?->department_id;

        if ($departmentId === null) {
            return [];
        }

        return LeaveRequest::query()
            ->with('employee:id,full_name')
            ->where('status', 'approved')
            ->where('employee_id', '!=', $request->employee_id)
            ->where('start_date', '<=', $request->end_date->toDateString())
            ->where('end_date', '>=', $request->start_date->toDateString())
            ->whereHas('employee', fn (Builder $query) => $query->where('department_id', $departmentId))
            ->orderBy('start_date')
            ->get()
            ->map(fn (LeaveRequest $leave): array => [
                'name'       => $leave->employee->full_name,
                'start_date' => $leave->start_date->toDateString(),
                'end_date'   => $leave->end_date->toDateString(),
            ])
            ->all();
    }

    /**
     * سجلات أيام الإجازة التي لم يحضر فيها الموظف. الحضور الفعلي لا يُمس
     */
    private function logs(LeaveRequest $request, Carbon $from, string $status, ?Carbon $to = null): Builder
    {
        return AttendanceLog::query()
            ->where('employee_id', $request->employee_id)
            ->whereBetween('date', [$from->toDateString(), ($to ?? $request->end_date)->toDateString()])
            ->where('status', $status)
            ->whereNull('check_in')
            ->whereNull('check_out');
    }

    /**
     * إعادة تقييم الأيام المسجلة بعد تغيّر الإجازة، ومعها جزاؤها التلقائي
     */
    private function refreshAttendance(LeaveRequest $request, Carbon $from, Carbon $to, string $status): void
    {
        try {
            foreach ($this->logs($request, $from, $status, $to)->orderBy('date')->get() as $log) {
                $this->attendance->processDailyAttendance($request->employee, $log->date->toDateString(), null, null);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw ValidationException::withMessages(['leave' => ["تعذر تصحيح الحضور: {$e->getMessage()}"]]);
        }
    }

    private function assertPayrollConfirmed(LeaveRequest $request, Carbon $from, string $status, bool $confirmed): void
    {
        $notice = $confirmed ? null : $this->postedPayrollNotice($request, $from, $this->logs($request, $from, $status)->exists());

        if ($notice !== null) {
            throw ValidationException::withMessages(['confirm_payroll' => [$notice]]);
        }
    }

    /**
     * راتب مُرحّل يشمل هذه الأيام ويتأثر بها: القرار صحيح، لكن الراتب لا يتغير من نفسه
     */
    private function postedPayrollNotice(LeaveRequest $request, Carbon $from, bool $changesAttendance): ?string
    {
        if ($request->leaveType->is_paid && ! $changesAttendance) {
            return null;
        }

        $periods = Payslip::query()
            ->with('batch.payPeriod')
            ->where('employee_id', $request->employee_id)
            ->whereHas('batch', fn (Builder $batch) => $batch->where('status', 'posted')
                ->whereHas('payPeriod', fn (Builder $period) => $period
                    ->where('start_date', '<=', $request->end_date->toDateString())
                    ->where('end_date', '>=', $from->toDateString())))
            ->get()
            ->map(fn (Payslip $payslip): ?string => $payslip->batch?->payPeriod?->name)
            ->filter()
            ->unique()
            ->implode('، ');

        return $periods === ''
            ? null
            : "راتب ({$periods}) مُرحّل ولن يتغير من نفسه. بعد القرار أعد حفظ المسير، أو سجّل الفرق في المدخلات المالية.";
    }

    /**
     * الموظف أولاً ثم الطلب، فلا يتداخل قراران على الموظف نفسه
     */
    private function lock(LeaveRequest $request, string $status, string $message): LeaveRequest
    {
        $this->lockEmployee($request->employee_id);

        $locked = LeaveRequest::query()->with(['employee', 'leaveType'])->lockForUpdate()->findOrFail($request->id);

        if ($locked->status !== $status) {
            throw ValidationException::withMessages(['leave' => [$message]]);
        }

        return $locked;
    }

    private function lockEmployee(int $employeeId): void
    {
        Employee::withInterns()->whereKey($employeeId)->lockForUpdate()->first();
    }
}
