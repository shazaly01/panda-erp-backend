<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

/**
 * مرتبة من الأفضل إلى الأسوأ
 */
enum ScenarioType: string
{
    case Good = 'good';
    case Expected = 'expected';
    case Bad = 'bad';
    case Disaster = 'disaster';

    public function label(): string
    {
        return match ($this) {
            self::Good     => 'كويس',
            self::Expected => 'متوقع',
            self::Bad      => 'سيئ',
            self::Disaster => 'كارثة',
        };
    }
}
