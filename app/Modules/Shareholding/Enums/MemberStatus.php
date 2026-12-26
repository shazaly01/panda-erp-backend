<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum MemberStatus: string
{
    case Pending = 'pending';     // لم يكمل سداد أول سهم
    case Active = 'active';
    case Suspended = 'suspended'; // مفصول بانتظار قرار تسوية أسهمه
    case Left = 'left';

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'لم يكتمل سداد أول سهم',
            self::Active    => 'عضو',
            self::Suspended => 'موقوف بانتظار التسوية',
            self::Left      => 'انتهت عضويته',
        };
    }
}
