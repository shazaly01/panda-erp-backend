<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

/**
 * المؤكد والتجريبي يُسجَّلان، والتقديري يُحسب من مؤكد سابق بتغير الدولار
 */
enum PriceStatus: string
{
    case Confirmed = 'confirmed';
    case Estimated = 'estimated';
    case Trial = 'trial';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'مؤكد',
            self::Estimated => 'تقديري',
            self::Trial     => 'تجريبي',
        };
    }
}
