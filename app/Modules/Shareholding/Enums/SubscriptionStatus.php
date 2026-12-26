<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum SubscriptionStatus: string
{
    case Open = 'open';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open      => 'قيد السداد',
            self::Completed => 'مكتمل',
            self::Cancelled => 'ملغي',
        };
    }
}
