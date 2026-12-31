<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Enums;

enum ApprovalMode: string
{
    case Always = 'always';
    case Above = 'above';
    case Never = 'never';

    public function label(): string
    {
        return match ($this) {
            self::Always => 'دائماً',
            self::Above  => 'فوق مبلغ محدد',
            self::Never  => 'بلا موافقة',
        };
    }
}
