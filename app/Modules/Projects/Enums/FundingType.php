<?php

declare(strict_types=1);

namespace App\Modules\Projects\Enums;

enum FundingType: string
{
    case Internal = 'internal';
    case External = 'external';

    public function label(): string
    {
        return match ($this) {
            self::Internal => 'تمويل من المنشأة',
            self::External => 'تمويل خارجي',
        };
    }
}
