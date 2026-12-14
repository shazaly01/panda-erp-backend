<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum CustodyCondition: string
{
    case New = 'new';
    case Good = 'good';
    case Fair = 'fair';
    case Poor = 'poor';

    public function label(): string
    {
        return match ($this) {
            self::New => 'جديدة',
            self::Good => 'جيدة',
            self::Fair => 'متوسطة',
            self::Poor => 'سيئة / متضررة',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
