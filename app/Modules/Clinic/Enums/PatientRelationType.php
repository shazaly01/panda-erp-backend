<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum PatientRelationType: string
{
    case SELF = 'self';
    case FATHER = 'father';
    case MOTHER = 'mother';
    case SPOUSE = 'spouse';
    case CHILD = 'child';
    case SIBLING = 'sibling';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::SELF => 'صاحب الحساب',
            self::FATHER => 'الأب',
            self::MOTHER => 'الأم',
            self::SPOUSE => 'الزوج / الزوجة',
            self::CHILD => 'ابن / ابنة',
            self::SIBLING => 'أخ / أخت',
            self::OTHER => 'قريب آخر',
        };
    }
}