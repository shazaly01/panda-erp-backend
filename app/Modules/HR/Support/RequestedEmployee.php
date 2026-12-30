<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Models\User;
use App\Modules\HR\Models\Employee;
use Illuminate\Validation\ValidationException;

/**
 * صاحب الطلب (إجازة أو سلفة): من يدير يختار الموظف، وغيره يطلب لنفسه
 */
final class RequestedEmployee
{
    public static function resolve(User $user, ?int $employeeId, bool $managesOthers): Employee
    {
        if ($managesOthers && $employeeId !== null) {
            return Employee::query()->find($employeeId)
                ?? throw ValidationException::withMessages(['employee_id' => ['الموظف المختار غير موجود أو متدرب.']]);
        }

        return $user->employee
            ?? throw ValidationException::withMessages([
                'employee_id' => ['حسابك غير مربوط بملف موظف. اطلب من الموارد البشرية ربطه من ملفك الوظيفي.'],
            ]);
    }
}
