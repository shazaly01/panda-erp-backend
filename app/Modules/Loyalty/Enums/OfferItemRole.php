<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum OfferItemRole: string
{
    case Target = 'target';  // مشمول بتخفيض السعر
    case Buy = 'buy';        // ما يجب شراؤه لنيل الهدية
    case Gift = 'gift';
}
