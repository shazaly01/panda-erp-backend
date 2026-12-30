<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * درجة النظام: تبدأ كاملة، ثم يُخصم منها حسب الحضور والجزاءات المعتمدة، وكل خصم له سطر بتاريخه وسببه
 */
class AppraisalSystemScoreService
{
    private const WORKING_TYPES = ['working_day', 'override_shift'];

    private const WARNINGS = [
        ViolationEscalationRule::ACTION_VERBAL_WARNING,
        ViolationEscalationRule::ACTION_WRITTEN_WARNING,
    ];

    private const ALREADY_DEDUCTED = [
        ViolationType::DETECTION_ATTENDANCE_LATE,
        ViolationType::DETECTION_ATTENDANCE_ABSENT,
    ];

    public function __construct(
        private readonly ScheduleResolutionService $schedule
    ) {}

    /**
     * @param Collection<int, AttendanceLog> $logs سجلات الموظف في الشهر
     * @param Collection<int, EmployeeDisciplinaryAction> $actions جزاءاته المعتمدة في الشهر
     * @return array{part: array<string, mixed>, attended_days: int, away_all_month: bool}
     */
    public function evaluate(Employee $employee, string $month, AppraisalPolicy $policy, Collection $logs, Collection $actions): array
    {
        $attendance = $this->readAttendance($employee, $month, $logs);
        $tracksAttendance = $policy->tracksAttendance();

        $lines = [
            ...($tracksAttendance ? $this->attendanceLines($attendance, $policy) : []),
            ...($policy->uses_penalties ? $this->penaltyLines($actions, $policy, $tracksAttendance) : []),
        ];
        usort($lines, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        // موظف لا يسجل حضوره في النظام أصلاً: لا نعطيه درجة كاملة ولا نحسبه غائباً الشهر كله
        $hasNoData = $tracksAttendance && $logs->isEmpty();
        $applies = $policy->system_weight > 0 && ! $hasNoData;

        return [
            'part' => [
                'weight'      => $policy->system_weight,
                'applies'     => $applies,
                'score'       => $applies ? round(max(0, $policy->system_weight - array_sum(array_column($lines, 'points'))), 2) : null,
                'reason'      => $policy->system_weight > 0 && $hasNoData ? 'لا يوجد له أي حضور مسجل في هذا الشهر' : null,
                'late_days'   => count($attendance['late']),
                'absent_days' => count($attendance['absent']),
                'lines'       => $applies ? $lines : [],
            ],
            'attended_days'  => $attendance['attended'],
            'away_all_month' => $attendance['away_all_month'],
        ];
    }

    /**
     * قراءة أيام الشهر: من حضر، ومن تأخر، ومن غاب بلا إجازة ولا عطلة
     *
     * @param Collection<int, AttendanceLog> $logs
     * @return array{attended: int, late: array<string, string>, absent: array<string, string>, away_all_month: bool}
     */
    private function readAttendance(Employee $employee, string $month, Collection $logs): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $end = $start->copy()->endOfMonth()->startOfDay();
        $today = Carbon::today();
        $this->schedule->ensureLoadedForEmployee($employee->id, $start->toDateString(), $end->toDateString());

        $logsByDate = $logs->keyBy(fn (AttendanceLog $log): string => $log->date->toDateString());
        $firstDay = $employee->join_date !== null && $employee->join_date->gt($start) ? $employee->join_date->copy()->startOfDay() : $start->copy();

        $attended = 0;
        $late = [];
        $absent = [];
        $isExpectedAtWork = false;

        for ($day = $firstDay; $day->lte($end); $day->addDay()) {
            $date = $day->toDateString();
            $log = $logsByDate->get($date);

            if ($log !== null && in_array($log->status, ['present', 'late'], true)) {
                $attended++;
                if ($log->status === 'late') {
                    $late[$date] = $log->check_in ? 'تأخير: حضر ' . substr((string) $log->check_in, 0, 5) : 'تأخير';
                }

                continue;
            }

            $type = $this->schedule->resolveForDate($employee, $day->copy())['type'];
            $hasNoSchedule = in_array($type, ['no_schedule', 'before_schedule'], true);
            $isExpectedAtWork = $isExpectedAtWork || $hasNoSchedule || in_array($type, self::WORKING_TYPES, true);

            if ($log !== null) {
                // الإيقاف والإجازة لا يُحسبان غياباً، والغياب المسجل يسقط إذا اعتُمدت له إجازة لاحقاً
                if ($log->status === 'absent' && ($hasNoSchedule || in_array($type, self::WORKING_TYPES, true))) {
                    $absent[$date] = 'غياب';
                }

                continue;
            }

            if ($day->lt($today) && in_array($type, self::WORKING_TYPES, true)) {
                $absent[$date] = 'غياب: لا توجد بصمة';
            }
        }

        return [
            'attended'       => $attended,
            'late'           => $late,
            'absent'         => $absent,
            'away_all_month' => $attended === 0 && ! $isExpectedAtWork,
        ];
    }

    /**
     * @return array<int, array{type: string, date: string, label: string, points: float}>
     */
    private function attendanceLines(array $attendance, AppraisalPolicy $policy): array
    {
        $lines = [];
        foreach (['late' => $policy->late_deduction, 'absent' => $policy->absence_deduction] as $type => $points) {
            foreach ($attendance[$type] as $date => $label) {
                $lines[] = ['type' => $type, 'date' => $date, 'label' => $label, 'points' => $points];
            }
        }

        return $lines;
    }

    /**
     * الجزاء الناتج عن تأخير أو غياب خُصم يومه من الحضور، فلا يُخصم مرة ثانية.
     * أما جزاء الانصراف المبكر فيُحسب، لأن يومه لم يُخصم.
     *
     * @param Collection<int, EmployeeDisciplinaryAction> $actions
     * @return array<int, array{type: string, date: string, label: string, points: float}>
     */
    private function penaltyLines(Collection $actions, AppraisalPolicy $policy, bool $tracksAttendance): array
    {
        return $actions
            ->reject(fn (EmployeeDisciplinaryAction $action): bool => $tracksAttendance
                && in_array($action->violationType?->detection_mode, self::ALREADY_DEDUCTED, true))
            ->map(fn (EmployeeDisciplinaryAction $action): array => [
                'type'   => 'penalty',
                'date'   => $action->violation_date->toDateString(),
                'label'  => implode(': ', array_filter([$action->action_type_label, $action->violationType?->name])),
                'points' => in_array($action->action_type, self::WARNINGS, true) ? $policy->warning_deduction : $policy->penalty_deduction,
            ])
            ->values()
            ->all();
    }
}
