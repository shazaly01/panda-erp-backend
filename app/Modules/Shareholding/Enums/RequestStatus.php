<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum RequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Settled = 'settled';     // مفصول صدر قرار تسوية أسهمه
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'بانتظار القرار',
            self::Approved  => 'موافق عليه',
            self::Settled   => 'تمت التسوية',
            self::Rejected  => 'مرفوض',
            self::Cancelled => 'ملغي',
        };
    }
}
