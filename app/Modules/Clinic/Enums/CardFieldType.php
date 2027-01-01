<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum CardFieldType: string
{
    case TEXT = 'text';
    case CHOICE = 'choice';
    // سنة، أو سنة وشهر، أو يوم كامل: المريض قد لا يذكر إلا «سنة 90»
    case DATE = 'date';
    // سبب الزيارة مع آخر دورة، ومنهما عمر الحمل وموعد الولادة
    case PREGNANCY = 'pregnancy';

    public function label(): string
    {
        return match ($this) {
            self::TEXT => 'كتابة حرة',
            self::CHOICE => 'اختيار من قائمة',
            self::DATE => 'تاريخ',
            self::PREGNANCY => 'حالة الحمل وآخر دورة',
        };
    }
}
