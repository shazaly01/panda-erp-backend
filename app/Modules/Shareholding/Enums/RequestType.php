<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum RequestType: string
{
    case Transfer = 'transfer';
    case Resignation = 'resignation';
    case Death = 'death';
    case Expulsion = 'expulsion';

    public function label(): string
    {
        return match ($this) {
            self::Transfer    => 'تنازل عن أسهم',
            self::Resignation => 'استقالة',
            self::Death       => 'وفاة',
            self::Expulsion   => 'فصل',
        };
    }
}
