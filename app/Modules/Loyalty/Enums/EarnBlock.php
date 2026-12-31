<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

/**
 * سبب عدم كسب الفاتورة نقاطاً، ليراه الكاشير ويشرحه للعميل
 */
enum EarnBlock: string
{
    case Disabled = 'disabled';
    case Credit = 'credit';
    case DailyLimit = 'daily_limit';

    public function label(): string
    {
        return match ($this) {
            self::Disabled   => 'كسب النقاط متوقف.',
            self::Credit     => 'الفاتورة غير المسددة بالكامل لا تكسب نقاطاً.',
            self::DailyLimit => 'بلغ العضو أقصى عدد فواتير تكسب نقاطاً اليوم.',
        };
    }
}
