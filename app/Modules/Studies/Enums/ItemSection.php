<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum ItemSection: string
{
    case Setup = 'setup';
    case Running = 'running';
    case Output = 'output';

    public function label(): string
    {
        return match ($this) {
            self::Setup   => 'التأسيس',
            self::Running => 'التشغيل',
            self::Output  => 'الإنتاج والبيع',
        };
    }

    public function priceType(): PriceType
    {
        return $this === self::Output ? PriceType::Sale : PriceType::Purchase;
    }
}
