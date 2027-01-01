<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum MedicalTermCategory: string
{
    case COMPLAINT = 'complaint';
    case DIAGNOSIS = 'diagnosis';
    // خيارات سؤال من أسئلة الكرت
    case FIELD = 'field';
    case CHRONIC = 'chronic';
    case ALERT = 'alert';

    /** قوائم مشتركة بين كل التخصصات */
    public function isGeneral(): bool
    {
        return in_array($this, [self::CHRONIC, self::ALERT], true);
    }
}
