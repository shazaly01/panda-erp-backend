<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum StudyCategory: string
{
    case Industry = 'industry';
    case Agriculture = 'agriculture';
    case Trade = 'trade';

    public function label(): string
    {
        return match ($this) {
            self::Industry    => 'صناعة',
            self::Agriculture => 'زراعة وإنتاج حيواني',
            self::Trade       => 'تجارة وخدمات',
        };
    }
}
