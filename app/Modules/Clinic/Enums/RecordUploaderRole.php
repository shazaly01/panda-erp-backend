<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum RecordUploaderRole: string
{
    case RECEPTION = 'reception';
    case LAB = 'lab';
    case DOCTOR = 'doctor';
    case PATIENT = 'patient';

    public function label(): string
    {
        return match ($this) {
            self::RECEPTION => 'الاستقبال',
            self::LAB => 'المعمل / الأشعة',
            self::DOCTOR => 'الطبيب',
            self::PATIENT => 'المريض',
        };
    }
}