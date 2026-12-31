<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum PointMovementType: string
{
    case Earn = 'earn';
    case Redeem = 'redeem';
    case Expire = 'expire';
    case Adjust = 'adjust';

    public function label(): string
    {
        return match ($this) {
            self::Earn   => 'كسب من فاتورة',
            self::Redeem => 'دفع بالنقاط',
            self::Expire => 'انتهاء صلاحية',
            self::Adjust => 'تسوية يدوية',
        };
    }
}
