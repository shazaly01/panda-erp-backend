<?php

declare(strict_types=1);

namespace App\Modules\Projects\Enums;

enum SettlementStatus: string
{
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Approved  => 'معتمدة',
            self::Cancelled => 'ملغاة',
        };
    }
}
