<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum PregnancyStatus: string
{
    case PREGNANT = 'pregnant';
    case DISORDER = 'disorder';
    case TRYING = 'trying';

    public function label(): string
    {
        return match ($this) {
            self::PREGNANT => 'حامل',
            self::DISORDER => 'اضطرابات',
            self::TRYING => 'تخطط للحمل',
        };
    }
}
