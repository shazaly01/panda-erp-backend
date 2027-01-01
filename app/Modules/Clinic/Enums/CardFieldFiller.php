<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum CardFieldFiller: string
{
    case RECEPTION = 'reception';
    case DOCTOR = 'doctor';
}
