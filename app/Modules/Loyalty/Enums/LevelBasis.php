<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum LevelBasis: string
{
    case Amount = 'amount';
    case Visits = 'visits';

    public function label(): string
    {
        return match ($this) {
            self::Amount => 'مبلغ المشتريات',
            self::Visits => 'عدد أيام الشراء',
        };
    }
}
