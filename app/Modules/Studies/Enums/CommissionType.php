<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum CommissionType: string
{
    case Percent = 'percent';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::Percent => 'نسبة',
            self::Fixed   => 'مبلغ ثابت',
        };
    }
}
