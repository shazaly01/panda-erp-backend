<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum Fulfilment: string
{
    case Referral = 'referral';
    case DirectSale = 'direct_sale';

    public function label(): string
    {
        return match ($this) {
            self::Referral   => 'توصيل بالمورد',
            self::DirectSale => 'بيع مباشر',
        };
    }
}
