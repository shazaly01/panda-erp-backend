<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum CenterStaffRole: string
{
    case CENTER_ADMIN = 'center_admin';
    case RECEPTION = 'reception';
    case LAB = 'lab';

    public function label(): string
    {
        return match ($this) {
            self::CENTER_ADMIN => 'مدير مركز صحي',
            self::RECEPTION => 'موظف استقبال',
            self::LAB => 'فني معمل / أشعة',
        };
    }
}