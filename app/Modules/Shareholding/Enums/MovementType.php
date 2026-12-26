<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum MovementType: string
{
    case Opening = 'opening';
    case Issue = 'issue';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case Withdrawal = 'withdrawal';

    public function label(): string
    {
        return match ($this) {
            self::Opening     => 'رصيد افتتاحي',
            self::Issue       => 'شراء أسهم',
            self::TransferIn  => 'استلام بالتنازل',
            self::TransferOut => 'تنازل لغيره',
            self::Withdrawal  => 'خروج من العضوية',
        };
    }
}
