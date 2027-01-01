<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class PregnancyCalculator
{
    // 40 أسبوعاً من أول يوم في آخر دورة، وهي نفسها «ناقص 3 أشهر وزائد 7 أيام»
    public const TERM_DAYS = 280;

    // بعد 42 أسبوعاً: غالباً تاريخ دورة من حمل سابق
    private const MAX_DAYS = 294;

    /** @return array{weeks: int, days: int, due_date: string, needs_review: bool}|null */
    public static function describe(string $lastPeriod, DateTimeInterface $on): ?array
    {
        $start = CarbonImmutable::parse($lastPeriod)->startOfDay();
        $elapsed = (int) $start->diffInDays(CarbonImmutable::parse($on->format('Y-m-d')), false);

        if ($elapsed < 0) {
            return null;
        }

        return [
            'weeks'        => intdiv($elapsed, 7),
            'days'         => $elapsed % 7,
            'due_date'     => $start->addDays(self::TERM_DAYS)->toDateString(),
            'needs_review' => $elapsed > self::MAX_DAYS,
        ];
    }
}
