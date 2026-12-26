<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Enums;

enum SurplusLineType: string
{
    case LegalReserve = 'legal_reserve';     // يتوقف عند بلوغه رأس المال ويتحول للاحتياطي العام
    case GeneralReserve = 'general_reserve'; // ينشئه الاحتساب ولا يُدخل ضمن السياسة
    case Fund = 'fund';

    public function label(): string
    {
        return match ($this) {
            self::LegalReserve   => 'احتياطي قانوني',
            self::GeneralReserve => 'احتياطي عام',
            self::Fund           => 'بند مخصص',
        };
    }
}
