<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum LeadStatus: string
{
    case New = 'new';
    case Connected = 'connected';
    case Bought = 'bought';
    case CommissionPaid = 'commission_paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::New            => 'جديد',
            self::Connected      => 'وصل بالمورد',
            self::Bought         => 'اشترى',
            self::CommissionPaid => 'قُبضت العمولة',
            self::Cancelled      => 'ملغي',
        };
    }
}
