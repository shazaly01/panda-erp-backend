<?php

declare(strict_types=1);

namespace App\Modules\Projects\Enums;

enum ProjectStatus: string
{
    case Planned = 'planned';
    case Active = 'active';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'قيد التجهيز',
            self::Active  => 'نشط',
            self::Closed  => 'منتهٍ',
        };
    }
}
