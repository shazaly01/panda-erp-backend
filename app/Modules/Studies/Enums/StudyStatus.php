<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum StudyStatus: string
{
    case Draft = 'draft';
    case ComingSoon = 'coming_soon';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft      => 'مسودة',
            self::ComingSoon => 'قريباً',
            self::Published  => 'منشورة',
        };
    }
}
