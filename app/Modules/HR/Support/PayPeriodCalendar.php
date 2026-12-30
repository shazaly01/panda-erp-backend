<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\Payslip;
use Carbon\Carbon;

/**
 * فترات راتب مجموعة دفع: الفترة تُصرف بعقد واحد، فتغيير الراتب يبدأ من أول يوم في فترة.
 */
final class PayPeriodCalendar
{
    public function __construct(private readonly int $payGroupId) {}

    public function periodContaining(string $date): ?PayPeriod
    {
        return PayPeriod::query()
            ->where('pay_group_id', $this->payGroupId)
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->orderByDesc('start_date')
            ->first();
    }

    /**
     * الأيام التي يمكن أن يبدأ منها راتب جديد لصاحب العقد: بداية كل فترة بعد عقده الحالي
     * وبعد آخر فترة اعتُمد راتبه عنها
     *
     * @return array<int, string>
     */
    public function salaryStartsFor(Contract $contract, int $count = 12): array
    {
        $after = max($contract->start_date->toDateString(), self::lastPaidDay((int) $contract->employee_id) ?? '');
        $from = today()->subMonths(2)->toDateString();

        $periods = PayPeriod::query()
            ->where('pay_group_id', $this->payGroupId)
            ->where('end_date', '>=', $from)
            ->orderBy('start_date')
            ->get(['start_date', 'end_date']);

        $starts = $periods->map(fn (PayPeriod $period): string => $period->start_date->toDateString());

        // فترات السنة القادمة قد لا تكون مولدة بعد: نكمل من آخر فترة بنفس الدورة
        $next = $periods->isNotEmpty() ? $periods->last()->end_date->copy()->addDay() : today()->startOfMonth();
        $frequency = PayGroup::withTrashed()->find($this->payGroupId)?->frequency;

        while ($starts->filter(fn (string $start): bool => $start > $after)->count() < $count) {
            $starts->push($next->toDateString());
            $next = $this->following($next, $frequency);
        }

        return $starts->unique()->filter(fn (string $start): bool => $start > $after)->take($count)->values()->all();
    }

    /**
     * آخر يوم في آخر فترة اعتُمد راتب الموظف عنها
     */
    public static function lastPaidDay(int $employeeId): ?string
    {
        $lastDay = PayPeriod::query()
            ->whereHas('payrollBatches', fn ($batch) => $batch
                ->where('status', 'posted')
                ->where('run_type', PayrollRunType::Regular->value)
                ->whereIn('id', Payslip::query()->where('employee_id', $employeeId)->select('payroll_batch_id')))
            ->max('end_date');

        return $lastDay === null ? null : Carbon::parse($lastDay)->toDateString();
    }

    private function following(Carbon $start, ?SalaryFrequency $frequency): Carbon
    {
        return match ($frequency) {
            SalaryFrequency::Weekly   => $start->copy()->addDays(7),
            SalaryFrequency::BiWeekly => $start->copy()->addDays(14),
            default                   => $start->copy()->addMonthNoOverflow(),
        };
    }
}
