<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use Carbon\CarbonInterface;

/**
 * أيام الإجازة: كل أيام الفترة من البداية إلى النهاية، بما فيها الراحة والعطلات
 */
final class LeaveDays
{
    public static function count(CarbonInterface $start, CarbonInterface $end): int
    {
        return $end->lt($start) ? 0 : (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
    }

    /**
     * الأيام موزعة على سنواتها، فكل سنة تُخصم من رصيدها
     *
     * @return array<int, int> السنة => عدد الأيام
     */
    public static function perYear(CarbonInterface $start, CarbonInterface $end): array
    {
        $days = [];

        for ($year = $start->year; $year <= $end->year; $year++) {
            $from = $year === $start->year ? $start : $start->copy()->setDate($year, 1, 1);
            $to = $year === $end->year ? $end : $end->copy()->setDate($year, 12, 31);

            $days[$year] = self::count($from, $to);
        }

        return $days;
    }
}
