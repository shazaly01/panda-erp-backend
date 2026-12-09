<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum VerificationStatus: string
{
    case APPROVED = 'approved';
    case PENDING = 'pending';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::APPROVED => 'معتمد',
            self::PENDING => 'بانتظار مراجعة الطبيب',
            self::REJECTED => 'مرفوض',
        };
    }
}