<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum PaymentMethod: string
{
    case Bank = 'bank'; // تحويل بنكي
    case Cash = 'cash'; // صرف نقدي (كاش من الخزينة)

    public function label(): string
    {
        return match ($this) {
            self::Bank => 'تحويل بنكي',
            self::Cash => 'نقدي (كاش)',
        };
    }
}
