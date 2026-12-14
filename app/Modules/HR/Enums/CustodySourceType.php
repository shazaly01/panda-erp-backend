<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum CustodySourceType: string
{
    case Manual = 'manual';
    case PurchaseIssue = 'purchase_issue';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'إدخال مباشر',
            self::PurchaseIssue => 'إذن صرف مخزني',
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
