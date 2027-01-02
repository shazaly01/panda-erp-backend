<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum PriceType: string
{
    case Purchase = 'purchase';
    case Sale = 'sale';

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'سعر شراء',
            self::Sale     => 'سعر بيع',
        };
    }
}
