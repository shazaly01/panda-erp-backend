<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Support\Collection;

/**
 * من يقيّم مَن؟
 * - المشرف: مشرفو قسم الموظف، أو أقرب إدارة أعلى لها مشرف.
 * - المدير: المدير المكتوب في ملف الموظف، وإلا فمشرف الإدارة الأعلى من مشرفه.
 * لا أحد يقيّم نفسه، ومن انتهت خدمته لا يقيّم أحداً.
 */
final class AppraisalHierarchy
{
    /**
     * حالات من ترك العمل
     */
    public const LEFT_STATUSES = [
        EmployeeStatus::Dismissed,
        EmployeeStatus::EndOfService,
    ];

    /**
     * @param Collection<int, Department> $departments مفهرسة بالمعرّف مع مشرفيها
     * @param Collection<int, Employee> $managers المديرون المكتوبون في ملفات الموظفين، مفهرسون بالمعرّف
     */
    private function __construct(
        private readonly Collection $departments,
        private readonly Collection $managers,
    ) {}

    public static function load(): self
    {
        $departments = Department::query()
            ->with(['supervisors' => fn ($query) => $query->whereNotIn('employees.status', self::LEFT_STATUSES)])
            ->get(['id', 'parent_id', 'name'])
            ->keyBy('id');

        $managers = Employee::query()
            ->whereIn('id', Employee::query()->whereNotNull('manager_id')->select('manager_id'))
            ->whereNotIn('status', self::LEFT_STATUSES)
            ->get(['id', 'full_name', 'user_id'])
            ->keyBy('id');

        return new self($departments, $managers);
    }

    /**
     * @return Collection<int, Employee>
     */
    public function supervisorsOf(Employee $employee): Collection
    {
        return $this->climb($employee, collect());
    }

    /**
     * @param bool $supervisorRates عند إغلاق جزء المشرف يكون مشرف القسم هو المدير المقيِّم
     * @return Collection<int, Employee>
     */
    public function managersOf(Employee $employee, bool $supervisorRates): Collection
    {
        $manager = $employee->manager_id !== null && (int) $employee->manager_id !== $employee->id
            ? $this->managers->get((int) $employee->manager_id)
            : null;

        if ($manager !== null) {
            return collect([$manager]);
        }

        return $this->climb($employee, $supervisorRates ? $this->supervisorsOf($employee)->pluck('id') : collect());
    }

    /**
     * أول إدارة صعوداً من قسم الموظف لها مشرف غير الموظف نفسه وغير المستبعدين
     *
     * @param Collection<int, int> $excludedIds
     * @return Collection<int, Employee>
     */
    private function climb(Employee $employee, Collection $excludedIds): Collection
    {
        $visited = [];
        $departmentId = $employee->department_id;

        while ($departmentId !== null && ! isset($visited[$departmentId])) {
            $visited[$departmentId] = true;
            $department = $this->departments->get($departmentId);

            if ($department === null) {
                break;
            }

            $found = $department->supervisors
                ->reject(fn (Employee $supervisor): bool => $supervisor->id === $employee->id || $excludedIds->contains($supervisor->id))
                ->values();

            if ($found->isNotEmpty()) {
                return $found;
            }

            $departmentId = $department->parent_id;
        }

        return collect();
    }
}
