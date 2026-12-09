<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum ShiftStatus: string
{
    case SCHEDULED = 'scheduled';
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::SCHEDULED => 'مجدولة',
            self::ACTIVE => 'نشطة',
            self::PAUSED => 'متوقفة مؤقتاً',
            self::CLOSED => 'مغلقة',
        };
    }

    public function isAcceptingQueue(): bool
    {
        return in_array($this, [self::SCHEDULED, self::ACTIVE, self::PAUSED], true);
    }
}