<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum OfferAudience: string
{
    case Everyone = 'everyone';
    case Members = 'members';
    case Segments = 'segments';

    public function label(): string
    {
        return match ($this) {
            self::Everyone => 'كل العملاء',
            self::Members  => 'كل الأعضاء',
            self::Segments => 'شرائح محددة',
        };
    }
}
