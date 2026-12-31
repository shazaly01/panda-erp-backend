<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

/**
 * حالة العرض تُحسب من تواريخه ولا تُحفظ، فلا يبقى عرض «ساري» بعد انتهائه
 */
enum OfferStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Ended = 'ended';
    case Stopped = 'stopped';

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'لم يبدأ',
            self::Active    => 'سارٍ',
            self::Ended     => 'منتهٍ',
            self::Stopped   => 'موقوف',
        };
    }
}
