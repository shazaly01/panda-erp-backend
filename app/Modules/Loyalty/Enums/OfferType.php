<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum OfferType: string
{
    case Price = 'price';
    case Gift = 'gift';

    public function label(): string
    {
        return match ($this) {
            self::Price => 'عرض سعر',
            self::Gift  => 'هدية منتج',
        };
    }
}
