<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum EmployeeActionType: string
{
    case Transfer = 'transfer';
    case Promotion = 'promotion';
    case Termination = 'termination';
    case Reinstatement = 'reinstatement';

    public function label(): string
    {
        return match ($this) {
            self::Transfer      => 'نقل',
            self::Promotion     => 'ترقية',
            self::Termination   => 'إنهاء خدمة',
            self::Reinstatement => 'إعادة للخدمة',
        };
    }
}
