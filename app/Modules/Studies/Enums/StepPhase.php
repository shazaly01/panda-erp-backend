<?php

declare(strict_types=1);

namespace App\Modules\Studies\Enums;

enum StepPhase: string
{
    case Setup = 'setup';
    case Running = 'running';
    case Marketing = 'marketing';

    public function label(): string
    {
        return match ($this) {
            self::Setup     => 'التأسيس',
            self::Running   => 'التشغيل',
            self::Marketing => 'التسويق والبيع',
        };
    }
}
