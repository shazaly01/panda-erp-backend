<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum DiscountType: string
{
    case Percentage = 'percentage';
    case Amount = 'amount';           // مبلغ يُخصم من كل وحدة
    case FixedPrice = 'fixed_price';  // سعر جديد للوحدة

    public function label(): string
    {
        return match ($this) {
            self::Percentage => 'نسبة',
            self::Amount     => 'مبلغ من كل وحدة',
            self::FixedPrice => 'سعر محدد للوحدة',
        };
    }
}
