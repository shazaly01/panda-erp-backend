<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * قراءة فقط: موقع المريض في الدور ووقت الدخول التقديري، دون كشف أي بيانات عن المرضى الآخرين.
 */
class PatientQueueService
{
    private const REFRESH_SECONDS = 15;
    private const MIN_SAMPLES = 3;

    public function live(Visit $visit): array
    {
        $visit->loadMissing(['shift', 'doctor']);

        $isPaused = $visit->shift?->status === ShiftStatus::PAUSED;
        $isQueued = $this->isQueuedToday($visit);
        $ahead = $isQueued ? $this->aheadOf($visit)->count() : null;
        $assignment = $visit->doctor?->medicalCenters()->where('clinic_centers.id', $visit->medical_center_id)->first();
        $delayReason = match (true) {
            ! $isQueued => null,
            $isPaused => 'doctor_paused',
            $this->emergencyEnteredAfter($visit) => 'emergency',
            default => null,
        };

        return [
            'visit_id'              => $visit->id,
            'queue_number'          => $visit->queue_number,
            'status'                => $visit->status->value,
            'status_label'          => $visit->status->label(),
            'shift_status'          => $visit->shift?->status?->value,
            'has_checked_in'        => $visit->check_in_at !== null,
            'room_number'           => $assignment?->pivot->room_number,
            'ahead_count'           => $ahead,
            'estimated_minutes'     => $isQueued && ! $isPaused
                ? $this->estimate($visit, $ahead, $this->expectedAheadOf($visit), (int) ($assignment?->pivot->consultation_minutes ?? $visit->doctor?->default_consultation_minutes ?? 15))
                : null,
            'delay_reason'          => $delayReason,
            'delay_message'         => match ($delayReason) {
                'doctor_paused' => 'الطبيب في استراحة قصيرة، مكانك في الدور محفوظ.',
                'emergency'     => 'دخلت حالة طارئة، فتأخر دورك قليلاً. مكانك محفوظ.',
                default         => null,
            },
            'updated_at'            => now()->toDateTimeString(),
            'refresh_after_seconds' => self::REFRESH_SECONDS,
        ];
    }

    /** @return Builder<Visit> المنتظرون فعلياً قبل هذه الزيارة */
    public function aheadOf(Visit $visit): Builder
    {
        return Visit::query()
            ->where('clinic_shift_id', $visit->clinic_shift_id)
            ->whereKeyNot($visit->id)
            ->whereIn('status', [VisitStatus::WAITING->value, VisitStatus::READY_FOR_REVIEW->value])
            ->where(fn (Builder $query) => $query
                ->where('sort_order', '<', $visit->sort_order)
                ->orWhere(fn (Builder $tie) => $tie->where('sort_order', $visit->sort_order)->where('id', '<', $visit->id)));
    }

    /**
     * المتوقع دخولهم قبله: من لم يحضر بعد يحسب أيضاً الحاجزين قبله الذين لم يتجاوزهم الطابور،
     * حتى لا يظن آخر الحاجزين أن دوره قريب لمجرد أن أحداً لم يصل المركز بعد.
     */
    public function expectedAheadOf(Visit $visit): int
    {
        $arrived = $this->aheadOf($visit)->count();

        if (! in_array($visit->status, [VisitStatus::BOOKED, VisitStatus::CONFIRMED], true)) {
            return $arrived;
        }

        $lastEnteredOrder = (int) Visit::where('clinic_shift_id', $visit->clinic_shift_id)
            ->whereNotNull('entered_at')
            ->max('sort_order');

        return $arrived + Visit::where('clinic_shift_id', $visit->clinic_shift_id)
            ->whereIn('status', [VisitStatus::BOOKED->value, VisitStatus::CONFIRMED->value])
            ->where('sort_order', '<', $visit->sort_order)
            ->where('sort_order', '>', $lastEnteredOrder)
            ->count();
    }

    private function isQueuedToday(Visit $visit): bool
    {
        return $visit->visit_date->isToday() && in_array($visit->status, [
            VisitStatus::BOOKED,
            VisitStatus::CONFIRMED,
            VisitStatus::WAITING,
            VisitStatus::READY_FOR_REVIEW,
        ], true);
    }

    private function emergencyEnteredAfter(Visit $visit): bool
    {
        return Visit::query()
            ->where('clinic_shift_id', $visit->clinic_shift_id)
            ->whereKeyNot($visit->id)
            ->where('booking_source', BookingSource::EMERGENCY->value)
            ->where('id', '>', $visit->id)
            ->where(fn (Builder $query) => $query
                ->where('status', VisitStatus::IN_CONSULTATION->value)
                ->orWhere(fn (Builder $waiting) => $waiting
                    ->where('status', VisitStatus::WAITING->value)
                    ->where('sort_order', '<', $visit->sort_order)))
            ->exists();
    }

    /** @return array{min: int, max: int} */
    private function estimate(Visit $visit, int $ahead, int $expectedAhead, int $defaultMinutes): array
    {
        $perVisit = $this->actualMinutesPerVisit($visit) ?? $defaultMinutes;
        $roomBusy = Visit::where('clinic_shift_id', $visit->clinic_shift_id)
            ->where('status', VisitStatus::IN_CONSULTATION->value)
            ->exists();
        $current = $roomBusy ? 0.5 : 0;

        $start = $visit->shift?->scheduled_start_time;
        $untilStart = $visit->shift?->status === ShiftStatus::SCHEDULED && $start !== null
            ? max(0, now()->diffInMinutes(CarbonImmutable::parse($visit->visit_date->toDateString() . ' ' . $start), false))
            : 0;

        return [
            'min' => $this->roundToFive($untilStart + ($ahead + $current) * $perVisit * 0.8),
            'max' => max(5, $this->roundToFive($untilStart + ($expectedAhead + $current) * $perVisit * 1.3)),
        ];
    }

    /** وسيط مدة الكشف الفعلية في الوردية؛ الوسيط لا يتأثر بمن خرج للمعمل وعاد. */
    private function actualMinutesPerVisit(Visit $visit): ?float
    {
        $durations = Visit::where('clinic_shift_id', $visit->clinic_shift_id)
            ->where('status', VisitStatus::COMPLETED->value)
            ->whereNotNull('entered_at')
            ->whereNotNull('exited_at')
            ->latest('exited_at')
            ->limit(10)
            ->get(['entered_at', 'exited_at'])
            ->map(fn (Visit $done): float => $done->entered_at->diffInMinutes($done->exited_at));

        return $durations->count() >= self::MIN_SAMPLES
            ? min(60.0, max(3.0, (float) $durations->median()))
            : null;
    }

    private function roundToFive(float $minutes): int
    {
        return (int) (round($minutes / 5) * 5);
    }
}
