<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Enums;

enum MovementType: string
{
    case Issue = 'issue';
    case Sale = 'sale';
    case Waste = 'waste';
    case Hospitality = 'hospitality';
    case Return = 'return';

    public function label(): string
    {
        return match ($this) {
            self::Issue => 'استلام من المخزن',
            self::Sale => 'بيع',
            self::Waste => 'تالف',
            self::Hospitality => 'ضيافة',
            self::Return => 'إرجاع للمخزن',
        };
    }

    /**
     * ما يُسجَّل يدوياً من شاشة القسم؛ الاستلام والبيع يأتيان من مستنداتهما
     *
     * @return list<string>
     */
    public static function manualValues(): array
    {
        return [self::Waste->value, self::Hospitality->value, self::Return->value];
    }
}
