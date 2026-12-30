<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum EmployeeActionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Executed = 'executed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /** لم تنته بعد: لا يُفتح للموظف قرار آخر معها */
    public const OPEN = [self::Pending, self::Approved];

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'بانتظار الاعتماد',
            self::Approved  => 'معتمد وينتظر موعده',
            self::Executed  => 'تم',
            self::Rejected  => 'مرفوض',
            self::Cancelled => 'ملغى',
        };
    }
}
