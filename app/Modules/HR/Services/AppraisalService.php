<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Enums\AppraisalGrade;
use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\DailyRating;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\MonthlyAppraisal;
use App\Modules\HR\Support\AppraisalHierarchy;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * نتيجة الموظف من 100: المشرف والنظام والمدير.
 * الجزء الذي لا ينطبق على الموظف يُستبعد وتُحسب الدرجة من الباقي، والجزء الذي لم يُقيَّم بعد يُبقي النتيجة «غير مكتملة».
 */
class AppraisalService
{
    public const STATUS_CLOSED = 'closed';                 // مقفل وثابت
    public const STATUS_COMPLETE = 'complete';             // مكتمل وينتظر الإقفال
    public const STATUS_INCOMPLETE = 'incomplete';         // ينتظر من يقيّمه
    public const STATUS_NOT_APPLICABLE = 'not_applicable'; // في إجازة الشهر كله

    public function __construct(
        private readonly AppraisalSystemScoreService $systemScore
    ) {}

    /**
     * موظفو الشهر: من هم في الخدمة، ومن ترك العمل خلاله
     */
    public function employeesFor(string $month, ?int $departmentId = null): Builder
    {
        [$start, $end] = $this->range($month);

        return Employee::query()
            ->where('join_date', '<=', $end)
            ->where(fn (Builder $query) => $query
                ->whereNotIn('status', AppraisalHierarchy::LEFT_STATUSES)
                ->orWhereIn('id', AttendanceLog::query()->whereBetween('date', [$start, $end])->select('employee_id'))
                ->orWhereIn('id', DailyRating::query()->whereBetween('date', [$start, $end])->select('employee_id')))
            ->when($departmentId, fn (Builder $query) => $query->whereIn('department_id', Department::whereDescendantOrSelf($departmentId)->pluck('id')))
            ->orderBy('full_name');
    }

    /**
     * @param Collection<int, Employee> $employees
     * @return Collection<int, array<string, mixed>> مفهرسة بمعرّف الموظف
     */
    public function evaluate(Collection $employees, string $month, AppraisalPolicy $policy, AppraisalHierarchy $hierarchy): Collection
    {
        [$start, $end] = $this->range($month);
        $ids = $employees->pluck('id');

        $appraisals = MonthlyAppraisal::query()->with(['supervisorRater', 'managerRater'])
            ->where('month', $month)->whereIn('employee_id', $ids)->get()->keyBy('employee_id');

        // المقفل يُقرأ كما حُفظ، فلا تُحمَّل بياناته
        $openIds = $ids->reject(fn (int $id): bool => $appraisals->get($id)?->closed_at !== null)->values();
        $employees->whereIn('id', $openIds)->loadMissing([
            'department', 'position', 'contracts.workingSchedule.lines.shift', 'currentContract.workingSchedule.lines.shift',
        ]);
        $ratings = DailyRating::query()->with('rater')->whereIn('employee_id', $openIds)
            ->whereBetween('date', [$start, $end])->orderBy('date')->get()->groupBy('employee_id');
        $logs = AttendanceLog::query()->whereIn('employee_id', $openIds)
            ->whereBetween('date', [$start, $end])->get()->groupBy('employee_id');
        $actions = EmployeeDisciplinaryAction::query()->approved()->with('violationType')->whereIn('employee_id', $openIds)
            ->whereBetween('violation_date', [$start, $end])->get()->groupBy('employee_id');

        return $employees->mapWithKeys(function (Employee $employee) use ($month, $policy, $hierarchy, $appraisals, $ratings, $logs, $actions): array {
            $appraisal = $appraisals->get($employee->id);

            if ($appraisal?->closed_at !== null) {
                return [$employee->id => ['status' => self::STATUS_CLOSED, 'closed_at' => $appraisal->closed_at->toDateString()] + $appraisal->result];
            }

            return [$employee->id => $this->evaluateOpen(
                $employee,
                $month,
                $policy,
                $hierarchy,
                $appraisal,
                $ratings->get($employee->id, collect()),
                $logs->get($employee->id, collect()),
                $actions->get($employee->id, collect()),
            )];
        });
    }

    /**
     * إقفال الشهر: تثبيت نتيجة كل من اكتمل تقييمه. من لم يكتمل يبقى مفتوحاً ويُقفل لاحقاً.
     *
     * @return array{closed: int, remaining: int}
     */
    public function close(string $month, int $userId): array
    {
        if ($month >= now()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => ['لا يُقفل الشهر قبل نهايته.']]);
        }

        return DB::transaction(function () use ($month, $userId): array {
            $results = $this->evaluate($this->employeesFor($month)->get(), $month, AppraisalPolicy::current(), AppraisalHierarchy::load());
            $complete = $results->where('status', self::STATUS_COMPLETE);

            foreach ($complete as $employeeId => $result) {
                MonthlyAppraisal::query()->updateOrCreate(['employee_id' => $employeeId, 'month' => $month], [
                    'total'     => $result['total'],
                    'result'    => $result,
                    'closed_at' => now(),
                    'closed_by' => $userId,
                ]);
            }

            return ['closed' => $complete->count(), 'remaining' => $results->where('status', self::STATUS_INCOMPLETE)->count()];
        });
    }

    /**
     * إعادة فتح نتيجة موظف واحد لتصحيحها، مع حفظ السبب ومن فتحها
     */
    public function reopen(Employee $employee, string $month, string $reason, int $userId): void
    {
        DB::transaction(function () use ($employee, $month, $reason, $userId): void {
            $appraisal = MonthlyAppraisal::query()->closed()
                ->where('employee_id', $employee->id)->where('month', $month)
                ->lockForUpdate()->first();

            if ($appraisal === null) {
                throw ValidationException::withMessages(['month' => ['نتيجة هذا الشهر مفتوحة أصلاً.']]);
            }

            $appraisal->update([
                'total'         => null,
                'result'        => null,
                'closed_at'     => null,
                'closed_by'     => null,
                'reopen_reason' => $reason,
                'reopened_at'   => now(),
                'reopened_by'   => $userId,
            ]);
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function range(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    /**
     * @param Collection<int, DailyRating> $ratings
     * @return array<string, mixed>
     */
    private function evaluateOpen(
        Employee $employee,
        string $month,
        AppraisalPolicy $policy,
        AppraisalHierarchy $hierarchy,
        ?MonthlyAppraisal $appraisal,
        Collection $ratings,
        Collection $logs,
        Collection $actions,
    ): array {
        $system = $this->systemScore->evaluate($employee, $month, $policy, $logs, $actions);
        $parts = [
            'supervisor' => $this->supervisorPart($employee, $policy, $hierarchy, $appraisal, $ratings, $system['attended_days']),
            'system'     => $system['part'],
            'manager'    => $this->managerPart($employee, $policy, $hierarchy, $appraisal),
        ];

        $applied = array_filter($parts, fn (array $part): bool => $part['applies']);
        $missing = array_keys(array_filter($applied, fn (array $part): bool => $part['score'] === null));
        $wasRated = $ratings->isNotEmpty() || $appraisal?->supervisor_grade !== null || ! empty($appraisal?->manager_grades);

        $status = match (true) {
            $applied === [], $system['away_all_month'] && ! $wasRated => self::STATUS_NOT_APPLICABLE,
            $missing !== [] => self::STATUS_INCOMPLETE,
            default => self::STATUS_COMPLETE,
        };

        $total = $status === self::STATUS_COMPLETE
            ? round(array_sum(array_column($applied, 'score')) / array_sum(array_column($applied, 'weight')) * 100, 1)
            : null;

        return [
            'employee' => [
                'id'              => $employee->id,
                'full_name'       => $employee->full_name,
                'employee_number' => $employee->employee_number,
                'department'      => $employee->department?->name,
                'position'        => $employee->position?->name,
            ],
            'month'       => $month,
            'status'      => $status,
            'total'       => $total,
            'grade_label' => $total === null ? null : AppraisalGrade::forTotal($total)->label(),
            'missing'     => $status === self::STATUS_INCOMPLETE ? $missing : [],
            'parts'       => $parts,
        ];
    }

    /**
     * @param Collection<int, DailyRating> $ratings
     * @return array<string, mixed>
     */
    private function supervisorPart(Employee $employee, AppraisalPolicy $policy, AppraisalHierarchy $hierarchy, ?MonthlyAppraisal $appraisal, Collection $ratings, int $attendedDays): array
    {
        $supervisors = $hierarchy->supervisorsOf($employee);
        $isDaily = $policy->ratesDaily();
        $applies = $policy->supervisor_weight > 0 && $supervisors->isNotEmpty();
        $grade = $appraisal?->supervisor_grade;

        $percent = match (true) {
            ! $applies => null,
            $isDaily => $ratings->avg(fn (DailyRating $rating): int => $rating->grade->percent()),
            default => $grade?->percent(),
        };

        return [
            'weight'        => $policy->supervisor_weight,
            'applies'       => $applies,
            'score'         => $this->score($percent, $policy->supervisor_weight),
            'reason'        => $policy->supervisor_weight > 0 && ! $applies ? 'لا يوجد مشرف فوقه' : null,
            'evaluators'    => $supervisors->pluck('full_name')->all(),
            'is_daily'      => $isDaily,
            'rated_days'    => $ratings->count(),
            'attended_days' => $policy->tracksAttendance() ? max($attendedDays, $ratings->count()) : null,
            'grade'         => $isDaily ? null : $grade?->value,
            'grade_label'   => $isDaily ? null : $grade?->label(),
            'note'          => $isDaily ? null : $appraisal?->supervisor_note,
            'rated_by'      => $isDaily ? null : $appraisal?->supervisorRater?->full_name,
            'ratings'       => $isDaily && $applies ? $ratings->map(fn (DailyRating $rating): array => [
                'date'        => $rating->date->toDateString(),
                'grade_label' => $rating->grade->label(),
                'score'       => $this->score($rating->grade->percent(), $policy->supervisor_weight),
                'note'        => $rating->note,
                'rated_by'    => $rating->rater?->full_name,
            ])->values()->all() : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function managerPart(Employee $employee, AppraisalPolicy $policy, AppraisalHierarchy $hierarchy, ?MonthlyAppraisal $appraisal): array
    {
        $applies = $policy->manager_weight > 0;
        $points = collect($appraisal?->manager_grades ?? [])->map(function (array $item): array {
            $grade = AppraisalGrade::from($item['grade']);

            return ['point' => $item['point'], 'grade' => $grade->value, 'grade_label' => $grade->label(), 'percent' => $grade->percent()];
        });

        return [
            'weight'     => $policy->manager_weight,
            'applies'    => $applies,
            'score'      => $applies ? $this->score($points->avg('percent'), $policy->manager_weight) : null,
            'reason'     => null,
            'evaluators' => $hierarchy->managersOf($employee, $policy->supervisor_weight > 0)->pluck('full_name')->all(),
            'points'     => $points->map(fn (array $point): array => [
                'point'       => $point['point'],
                'grade'       => $point['grade'],
                'grade_label' => $point['grade_label'],
                'score'       => $this->score($point['percent'], $policy->manager_weight / max(1, $points->count())),
            ])->values()->all(),
            'note'       => $appraisal?->manager_note,
            'rated_by'   => $appraisal?->managerRater?->full_name,
        ];
    }

    private function score(int|float|null $percent, int|float $weight): ?float
    {
        return $percent === null ? null : round($percent * $weight / 100, 2);
    }
}
