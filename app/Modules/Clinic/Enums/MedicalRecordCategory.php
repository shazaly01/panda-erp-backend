<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum MedicalRecordCategory: string
{
    case PRESCRIPTION = 'prescription';
    case LAB = 'lab';
    case RADIOLOGY = 'radiology';
    case REPORT = 'report';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PRESCRIPTION => 'روشتة / وصفة طبية',
            self::LAB => 'تحليل مخبري',
            self::RADIOLOGY => 'أشعة / تصوير طبي',
            self::REPORT => 'تقرير طبي',
            self::OTHER => 'مرفق آخر',
        };
    }
}