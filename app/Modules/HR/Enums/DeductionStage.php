<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum DeductionStage: string
{
    case PreNet = 'pre_net';   // استقطاع قانوني/أساسي قبل الصافي (الضريبة، التأمينات الاجتماعية)
    case PostNet = 'post_net'; // استقطاع شخصي/اختياري بعد الصافي (السلف، الكشوفات، الجمعية، الصندوق)

    public function label(): string
    {
        return match ($this) {
            self::PreNet => 'قبل الصافي (قانوني/أساسي)',
            self::PostNet => 'بعد الصافي (استقطاع شخصي)',
        };
    }
}
