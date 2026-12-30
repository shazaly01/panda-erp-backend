<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Models\LeaveBalance;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\LeaveType;
use App\Modules\HR\Support\LeaveDays;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * رصيد الإجازات من مكان واحد: للطلب والاعتماد وشاشة الأرصدة ومستحقات نهاية الخدمة.
 *
 * من ليس له سجل رصيد يستحق أيام النوع كاملة، ويُنشأ سجله عند أول خصم أو تعديل.
 * الإجازة بدون راتب لا رصيد لها، لأن الراتب يخصم أيامها.
 */
class LeaveBalanceService
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function forEmployee(int $employeeId, int $year): Collection
    {
        return $this->forEmployees([$employeeId], $year)[$employeeId];
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<int, Collection<int, array<string, mixed>>> رقم الموظف => رصيد كل نوع
     */
    public function forEmployees(array $employeeIds, int $year): array
    {
        $types = LeaveType::query()->where('is_paid', true)->orderBy('id')->get();

        $rows = LeaveBalance::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('year', $year)
            ->get()
            ->groupBy('employee_id');

        $pending = $this->pendingDays($employeeIds, $year);

        $balances = [];
        foreach ($employeeIds as $employeeId) {
            $employeeRows = ($rows[$employeeId] ?? collect())->keyBy('leave_type_id');

            $balances[$employeeId] = $types->map(function (LeaveType $type) use ($employeeRows, $pending, $employeeId, $year): array {
                $row = $employeeRows->get($type->id);

                return [
                    'leave_type_id' => $type->id,
                    'name'          => $type->name,
                    'year'          => $year,
                    'allocated'     => (float) ($row?->total_allocated ?? $type->max_days_per_year),
                    'used'          => (float) ($row?->used_days ?? 0),
                    'remaining'     => (float) ($row?->balance ?? $type->max_days_per_year),
                    'pending'       => (float) ($pending[$employeeId][$type->id] ?? 0),
                ];
            })->values();
        }

        return $balances;
    }

    /**
     * السنة الأولى التي لا يكفي رصيدها، أو null إذا كفى
     *
     * @param  array<int, int>  $daysPerYear
     * @param  bool  $reservePending  احتساب الطلبات المعلقة الأخرى محجوزة
     */
    public function shortage(LeaveRequest $request, array $daysPerYear, bool $reservePending): ?string
    {
        if (! $request->leaveType->is_paid) {
            return null;
        }

        foreach ($daysPerYear as $year => $days) {
            $balance = $this->forEmployee($request->employee_id, $year)->firstWhere('leave_type_id', $request->leave_type_id);
            $reserved = 0.0;

            if ($reservePending) {
                $reserved = $this->pendingDays([$request->employee_id], $year, $request->id)[$request->employee_id][$request->leave_type_id] ?? 0.0;
            }

            if ($balance['remaining'] - $reserved < $days) {
                return "رصيد ({$balance['name']}) لسنة {$year} لا يكفي: المتبقي " . self::number($balance['remaining'])
                    . ($reserved > 0 ? '، منها ' . self::number($reserved) . ' في طلبات معلقة' : '')
                    . "، والمطلوب {$days}.";
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $daysPerYear
     */
    public function take(LeaveRequest $request, array $daysPerYear): void
    {
        $this->move($request, $daysPerYear, 1);
    }

    /**
     * @param  array<int, int>  $daysPerYear
     */
    public function giveBack(LeaveRequest $request, array $daysPerYear): void
    {
        $this->move($request, $daysPerYear, -1);
    }

    /**
     * تعديل الموارد البشرية: المتبقي الفعلي للموظف (رصيد سابق، أو أيام أخذها قبل النظام، أو موظف جديد)
     */
    public function setRemaining(int $employeeId, LeaveType $type, int $year, float $remaining): void
    {
        DB::transaction(function () use ($employeeId, $type, $year, $remaining): void {
            $row = $this->lockedRow($employeeId, $type, $year);

            $row->update([
                'balance'         => $remaining,
                'total_allocated' => $remaining + (float) $row->used_days,
            ]);
        });
    }

    /**
     * تغيير أيام النوع يسري على السنة الحالية وما بعدها لمن لم تُعدّل الموارد البشرية رصيده
     */
    public function followTypeDays(LeaveType $type, float $previousDays): void
    {
        $days = (float) $type->max_days_per_year;

        if ($days === $previousDays) {
            return;
        }

        LeaveBalance::query()
            ->where('leave_type_id', $type->id)
            ->where('year', '>=', today()->year)
            ->where('total_allocated', $previousDays)
            ->update([
                'total_allocated' => $days,
                'balance'         => DB::raw('balance + ' . ($days - $previousDays)),
            ]);
    }

    /**
     * @param  array<int, int>  $daysPerYear
     */
    private function move(LeaveRequest $request, array $daysPerYear, int $direction): void
    {
        if (! $request->leaveType->is_paid) {
            return;
        }

        foreach (array_filter($daysPerYear) as $year => $days) {
            $row = $this->lockedRow($request->employee_id, $request->leaveType, $year);

            $row->update([
                'used_days' => (float) $row->used_days + $direction * $days,
                'balance'   => (float) $row->balance - $direction * $days,
            ]);
        }
    }

    private function lockedRow(int $employeeId, LeaveType $type, int $year): LeaveBalance
    {
        $key = ['employee_id' => $employeeId, 'leave_type_id' => $type->id, 'year' => $year];

        LeaveBalance::query()->firstOrCreate($key, [
            'total_allocated' => $type->max_days_per_year,
            'used_days'       => 0,
            'balance'         => $type->max_days_per_year,
        ]);

        return LeaveBalance::query()->where($key)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<int, array<int, float>> رقم الموظف => رقم النوع => الأيام المعلقة في السنة
     */
    private function pendingDays(array $employeeIds, int $year, ?int $exceptRequestId = null): array
    {
        $days = [];

        LeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'pending')
            ->where('start_date', '<=', "{$year}-12-31")
            ->where('end_date', '>=', "{$year}-01-01")
            ->when($exceptRequestId !== null, fn ($query) => $query->whereKeyNot($exceptRequestId))
            ->get()
            ->each(function (LeaveRequest $request) use (&$days, $year): void {
                $days[$request->employee_id][$request->leave_type_id] = ($days[$request->employee_id][$request->leave_type_id] ?? 0.0)
                    + (LeaveDays::perYear(Carbon::parse($request->start_date), Carbon::parse($request->end_date))[$year] ?? 0);
            });

        return $days;
    }

    private static function number(float $days): string
    {
        return rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
    }
}
