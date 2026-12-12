<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum DisbursementMode: string
{
    case CurrentFirst = 'current_first';                       // تغطية الشهر الحالي أولاً ثم الفائض للتراكمي (وعند العجز نسبياً على الشهر الحالي)
    case CumulativeProportional = 'cumulative_proportional';   // توزيع السيولة نسبياً على إجمالي المستحق التراكمي (الشهر الحالي + المتأخرات)

    public function label(): string
    {
        return match ($this) {
            self::CurrentFirst => 'الشهر الحالي أولاً ثم الفائض للتراكمي',
            self::CumulativeProportional => 'توزيع نسبي على إجمالي التراكمي',
        };
    }
}
