<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum DistributionStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft     => 'مسودة',
            self::Approved  => 'معتمد',
            self::Cancelled => 'ملغي',
        };
    }
}
