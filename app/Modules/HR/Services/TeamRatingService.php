<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Models\User;
use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\DailyRating;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\MonthlyAppraisal;
use App\Modules\HR\Support\AppraisalHierarchy;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * شاشة «تقييم فريقي»: تقييم اليوم للمشرف، وتقييم الشهر للمدير.
 * من يملك صلاحية الإدارة يختار قسماً ويقيّم نيابة عن مشرفه أو مديره.
 */
class TeamRatingService
{
    /**
     * المشرف يُكمل ما نسيه خلال هذه الأيام فقط، حتى يبقى التقييم يومياً فعلاً
     */
    public const LATE_ENTRY_DAYS = 7;

    public function __construct(
        private readonly AppraisalService $appraisals,
        private readonly ScheduleResolutionService $schedule,
    ) {}

    /**
     * التبويبات التي تخص هذا المستخدم
     *
     * @return array<int, string>
     */
    public function tabs(User $user, AppraisalPolicy $policy): array
    {
        if (! $policy->exists) {
            return [];
        }

        $isManager = $user->can('manage', MonthlyAppraisal::class);
        $hierarchy = AppraisalHierarchy::load();
        $month = now()->format('Y-m');

        return array_values(array_filter([
            $policy->ratesDaily() && ($isManager || $this->dayTeam($user, today()->toDateString(), null, $hierarchy)->isNotEmpty()) ? 'day' : null,
            $isManager && ($policy->manager_weight > 0 || $policy->supervisorRatesMonthly())
                || $this->monthTeam($user, $month, null, $policy, $hierarchy)->isNotEmpty() ? 'month' : null,
        ]));
    }

    /**
     * فريق اليوم: الحاضرون أولاً، ثم من لم يحضر مع سبب غيابه
     *
     * @return array<string, mixed>
     */
    public function day(User $user, string $date, ?int $departmentId): array
    {
        $policy = $this->policy();
        $this->assertDaily($policy);

        $team = $this->dayTeam($user, $date, $departmentId, AppraisalHierarchy::load());
        $team->loadMissing(['department', 'position', 'contracts.workingSchedule.lines.shift', 'currentContract.workingSchedule.lines.shift']);
        $ids = $team->pluck('id');

        $from = Carbon::parse($date)->min(today()->subDays(self::LATE_ENTRY_DAYS))->toDateString();
        $to = today()->toDateString();
        $logs = AttendanceLog::query()->whereIn('employee_id', $ids)->whereBetween('date', [$from, $to])->get()
            ->groupBy(fn (AttendanceLog $log): string => $log->date->toDateString());
        $ratings = DailyRating::query()->with('rater')->whereIn('employee_id', $ids)->whereBetween('date', [$from, $to])->get()
            ->groupBy(fn (DailyRating $rating): string => $rating->date->toDateString());

        $dayLogs = $logs->get($date, collect())->keyBy('employee_id');
        $dayRatings = $ratings->get($date, collect())->keyBy('employee_id');
        $lockedIds = $this->lockedIds($ids, substr($date, 0, 7));

        return [
            'date'         => $date,
            'is_editable'  => $this->canEnter($user, $date),
            'pending_days' => $departmentId === null ? $this->pendingDays($team, $policy, $logs, $ratings) : [],
            'items'        => $team->map(function (Employee $employee) use ($date, $policy, $dayLogs, $dayRatings, $lockedIds, $from, $to): array {
                $rating = $dayRatings->get($employee->id);
                $presence = $this->presence($employee, $date, $policy, $dayLogs->get($employee->id), $dayLogs->isNotEmpty(), $from, $to);

                return [
                    'employee'  => $this->card($employee),
                    'is_away'   => $presence['is_away'],
                    'presence'  => $presence['label'],
                    'grade'     => $rating?->grade->value,
                    'note'      => $rating?->note,
                    'rated_by'  => $rating?->rater?->full_name,
                    'is_locked' => $lockedIds->contains($employee->id),
                ];
            })->sortBy('is_away')->values()->all(),
        ];
    }

    /**
     * @param array<int, array{employee_id: int, grade: string, note?: string|null}> $ratings
     */
    public function saveDay(User $user, string $date, array $ratings): int
    {
        $this->assertDaily($this->policy());

        if (! $this->canEnter($user, $date)) {
            throw ValidationException::withMessages(['date' => ['انتهت مهلة تقييم هذا اليوم (' . self::LATE_ENTRY_DAYS . ' أيام).']]);
        }

        $hierarchy = AppraisalHierarchy::load();
        $canManage = $user->can('manage', MonthlyAppraisal::class);
        $employees = $this->employees(array_column($ratings, 'employee_id'));

        foreach ($employees as $employee) {
            $supervisorIds = $hierarchy->supervisorsOf($employee)->pluck('id');
            $this->assertMayRate($user, $employee, $supervisorIds->isNotEmpty() && ($canManage || $supervisorIds->contains($user->employee?->id)));
        }
        $this->assertUnlocked($employees, substr($date, 0, 7));

        DB::transaction(function () use ($ratings, $date, $user): void {
            foreach ($ratings as $rating) {
                DailyRating::query()->updateOrCreate(
                    ['employee_id' => $rating['employee_id'], 'date' => $date],
                    ['grade' => $rating['grade'], 'note' => $rating['note'] ?? null, 'rated_by' => $user->id],
                );
            }
        });

        return count($ratings);
    }

    /**
     * فريق الشهر، ومع كل موظف ما وصل إليه تقييمه حتى الآن
     *
     * @return array<string, mixed>
     */
    public function month(User $user, string $month, ?int $departmentId): array
    {
        $policy = $this->policy();
        $hierarchy = AppraisalHierarchy::load();
        $team = $this->monthTeam($user, $month, $departmentId, $policy, $hierarchy);
        $results = $this->appraisals->evaluate($team, $month, $policy, $hierarchy);

        return [
            'month' => $month,
            'items' => $team->map(fn (Employee $employee): array => $results->get($employee->id) + [
                'can_rate'  => $this->monthRoles($user, $employee, $policy, $hierarchy),
                'is_locked' => $results->get($employee->id)['status'] === AppraisalService::STATUS_CLOSED,
            ])->reject(fn (array $item): bool => $item['status'] === AppraisalService::STATUS_NOT_APPLICABLE)->values()->all(),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $ratings
     */
    public function saveMonth(User $user, string $month, array $ratings): int
    {
        $policy = $this->policy();
        $hierarchy = AppraisalHierarchy::load();
        $employees = $this->employees(array_column($ratings, 'employee_id'));

        foreach ($ratings as $rating) {
            $employee = $employees->get($rating['employee_id']);
            $roles = $this->monthRoles($user, $employee, $policy, $hierarchy);
            $this->assertMayRate($user, $employee, (! isset($rating['supervisor_grade']) || $roles['supervisor'])
                && (! isset($rating['manager_grades']) || $roles['manager']));
        }
        $this->assertUnlocked($employees, $month);

        DB::transaction(function () use ($ratings, $month, $user, $policy): void {
            foreach ($ratings as $rating) {
                MonthlyAppraisal::query()->updateOrCreate(
                    ['employee_id' => $rating['employee_id'], 'month' => $month],
                    [
                        ...(isset($rating['supervisor_grade']) ? [
                            'supervisor_grade'    => $rating['supervisor_grade'],
                            'supervisor_note'     => $rating['supervisor_note'] ?? null,
                            'supervisor_rated_by' => $user->id,
                        ] : []),
                        ...(isset($rating['manager_grades']) ? [
                            // اسم النقطة يُحفظ مع تقديرها، فتغييره في الإعداد لا يغيّر ما قُيّم
                            'manager_grades'   => array_map(
                                fn (string $point, string $grade): array => ['point' => $point, 'grade' => $grade],
                                $policy->manager_points,
                                $rating['manager_grades'],
                            ),
                            'manager_note'     => $rating['manager_note'] ?? null,
                            'manager_rated_by' => $user->id,
                        ] : []),
                    ],
                );
            }
        });

        return count($ratings);
    }

    // --- الفريق ---

    /**
     * @return Collection<int, Employee>
     */
    private function dayTeam(User $user, string $date, ?int $departmentId, AppraisalHierarchy $hierarchy): Collection
    {
        $myId = $user->employee?->id;

        return $this->appraisals->employeesFor(substr($date, 0, 7), $departmentId)
            ->whereNotIn('status', AppraisalHierarchy::LEFT_STATUSES)
            ->where('join_date', '<=', $date)
            ->get()
            ->filter(function (Employee $employee) use ($hierarchy, $departmentId, $myId): bool {
                $supervisors = $hierarchy->supervisorsOf($employee);

                return $employee->id !== $myId && $supervisors->isNotEmpty()
                    && ($departmentId !== null || $supervisors->contains('id', $myId));
            })
            ->values();
    }

    /**
     * دون اختيار قسم: فريق المستخدم، ومعه من لا مدير له إن كان من الموارد البشرية
     *
     * @return Collection<int, Employee>
     */
    private function monthTeam(User $user, string $month, ?int $departmentId, AppraisalPolicy $policy, AppraisalHierarchy $hierarchy): Collection
    {
        return $this->appraisals->employeesFor($month, $departmentId)->get()
            ->filter(function (Employee $employee) use ($user, $departmentId, $policy, $hierarchy): bool {
                $roles = $this->monthRoles($user, $employee, $policy, $hierarchy, ownTeamOnly: $departmentId === null);

                return $roles['supervisor'] || $roles['manager'];
            })
            ->values();
    }

    /**
     * ما يحق للمستخدم تقييمه في هذا الموظف آخر الشهر
     *
     * @return array{supervisor: bool, manager: bool}
     */
    private function monthRoles(User $user, Employee $employee, AppraisalPolicy $policy, AppraisalHierarchy $hierarchy, bool $ownTeamOnly = false): array
    {
        $myId = $user->employee?->id;
        if ($employee->id === $myId) {
            return ['supervisor' => false, 'manager' => false];
        }

        $canManage = $user->can('manage', MonthlyAppraisal::class);
        $supervisors = $policy->supervisorRatesMonthly() ? $hierarchy->supervisorsOf($employee) : collect();
        $managers = $policy->manager_weight > 0 ? $hierarchy->managersOf($employee, $policy->supervisor_weight > 0) : collect();

        return [
            'supervisor' => $supervisors->isNotEmpty() && ($supervisors->contains('id', $myId) || ($canManage && ! $ownTeamOnly)),
            'manager'    => $policy->manager_weight > 0
                && ($managers->contains('id', $myId) || ($canManage && (! $ownTeamOnly || $managers->isEmpty()))),
        ];
    }

    // --- اليوم ---

    /**
     * @return array{is_away: bool, label: string|null}
     */
    private function presence(Employee $employee, string $date, AppraisalPolicy $policy, ?AttendanceLog $log, bool $dayHasLogs, string $from, string $to): array
    {
        if ($log !== null && in_array($log->status, ['present', 'late'], true)) {
            return ['is_away' => false, 'label' => $log->status === 'late' ? 'متأخر' : null];
        }

        $this->schedule->ensureLoadedForEmployee($employee->id, $from, $to);
        $resolution = $this->schedule->resolveForDate($employee, Carbon::parse($date));

        return match (true) {
            $resolution['type'] === 'leave_day' => ['is_away' => true, 'label' => 'في إجازة'],
            $log?->status === 'suspended' => ['is_away' => true, 'label' => 'موقوف'],
            $resolution['is_off_day'] => ['is_away' => true, 'label' => 'يوم راحة'],
            $resolution['type'] === 'exception' => ['is_away' => true, 'label' => 'عطلة'],
            ! $policy->tracksAttendance() => ['is_away' => false, 'label' => null],
            $log?->status === 'absent' => ['is_away' => true, 'label' => 'غائب'],
            // إذا لم تصل أي بصمة لهذا اليوم بعد، فلا نعرف من غاب
            default => ['is_away' => $dayHasLogs, 'label' => 'لم يبصم'],
        };
    }

    /**
     * أيام سابقة حضر فيها الفريق ولم يُقيَّم كله، من يوم بدء العمل بالتقييم
     *
     * @param Collection<int, Employee> $team
     * @return array<int, string>
     */
    private function pendingDays(Collection $team, AppraisalPolicy $policy, Collection $logs, Collection $ratings): array
    {
        $days = [];
        $first = today()->subDays(self::LATE_ENTRY_DAYS)->max($policy->created_at->copy()->startOfDay());

        for ($day = $first; $day->lt(today()); $day->addDay()) {
            $date = $day->toDateString();
            $ratedIds = $ratings->get($date, collect())->pluck('employee_id');

            if ($policy->tracksAttendance()) {
                $attendedIds = $logs->get($date, collect())->whereIn('status', ['present', 'late'])->pluck('employee_id');
                $isPending = $attendedIds->diff($ratedIds)->diff($this->lockedIds($attendedIds, substr($date, 0, 7)))->isNotEmpty();
            } else {
                // دون حضور لا نعرف من عمل، فيكفي أن اليوم يوم عمل ولم يُقيَّم فيه أحد
                $isPending = $ratedIds->isEmpty() && $team->contains(
                    fn (Employee $employee): bool => $this->schedule->resolveForDate($employee, $day->copy())['type'] === 'working_day'
                );
            }

            if ($isPending) {
                $days[] = $date;
            }
        }

        return $days;
    }

    private function canEnter(User $user, string $date): bool
    {
        return $date <= today()->toDateString()
            && ($date >= today()->subDays(self::LATE_ENTRY_DAYS)->toDateString() || $user->can('manage', MonthlyAppraisal::class));
    }

    // --- التحقق ---

    private function policy(): AppraisalPolicy
    {
        $policy = AppraisalPolicy::current();

        if (! $policy->exists) {
            throw ValidationException::withMessages(['policy' => ['لم يُضبط تقييم الأداء بعد. احفظ إعداده أولاً.']]);
        }

        return $policy;
    }

    private function assertDaily(AppraisalPolicy $policy): void
    {
        if (! $policy->ratesDaily()) {
            throw ValidationException::withMessages(['policy' => ['التقييم اليومي غير مفعّل في الإعداد.']]);
        }
    }

    private function assertMayRate(User $user, Employee $employee, bool $allowed): void
    {
        if (! $allowed || $employee->id === $user->employee?->id) {
            throw ValidationException::withMessages(['ratings' => ["لا يحق لك تقييم {$employee->full_name}."]]);
        }
    }

    /**
     * @param Collection<int, Employee> $employees
     */
    private function assertUnlocked(Collection $employees, string $month): void
    {
        $locked = $this->lockedIds($employees->pluck('id'), $month);

        if ($locked->isNotEmpty()) {
            throw ValidationException::withMessages(['ratings' => ["أُقفل الشهر للموظف {$employees->get($locked->first())->full_name}."]]);
        }
    }

    /**
     * @param Collection<int, int> $employeeIds
     * @return Collection<int, int>
     */
    private function lockedIds(Collection $employeeIds, string $month): Collection
    {
        return MonthlyAppraisal::query()->closed()->where('month', $month)->whereIn('employee_id', $employeeIds)->pluck('employee_id');
    }

    /**
     * @param array<int, int> $ids
     * @return Collection<int, Employee>
     */
    private function employees(array $ids): Collection
    {
        $employees = Employee::query()->whereIn('id', $ids)->get()->keyBy('id');

        if ($employees->count() !== count($ids)) {
            throw ValidationException::withMessages(['ratings' => ['أحد الموظفين غير موجود. حدّث الصفحة.']]);
        }

        return $employees;
    }

    /**
     * @return array<string, mixed>
     */
    private function card(Employee $employee): array
    {
        return [
            'id'              => $employee->id,
            'full_name'       => $employee->full_name,
            'employee_number' => $employee->employee_number,
            'department'      => $employee->department?->name,
            'position'        => $employee->position?->name,
        ];
    }
}
