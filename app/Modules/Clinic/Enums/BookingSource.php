<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum BookingSource: string
{
    case APP = 'app';
    case WALK_IN = 'walk_in';
    case EMERGENCY = 'emergency';
    case RECEPTION = 'reception';

    public function label(): string
    {
        return match ($this) {
            self::APP => 'تطبيق المريض',
            self::WALK_IN => 'حضور مباشر',
            self::EMERGENCY => 'حالة طارئة',
            self::RECEPTION => 'حجز الاستقبال',
        };
    }

    public function queuePrefix(): string
    {
        return match ($this) {
            self::APP => 'A',
            self::WALK_IN => 'W',
            self::EMERGENCY => 'E',
            self::RECEPTION => 'R',
        };
    }
}