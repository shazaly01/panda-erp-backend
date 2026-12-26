<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\MedicalCenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * قراءة فقط: يعرض فترات الأطباء المتاحة من جداول الدوام مع حجوزات الورديات الفعلية.
 * القرار النهائي عند الحجز يبقى في ClinicVisitService.
 */
class DoctorAvailabilityService
{
    /**
     * @param  Collection<int, Doctor>  $doctors
     * @return Collection<int, Collection<int, array<string, mixed>>> الفترات مرتبة زمنياً لكل طبيب
     */
    public function slotsFor(Collection $doctors, ?int $centerId = null, ?int $daysAhead = null): Collection
    {
        if ($doctors->isEmpty()) {
            return collect();
        }

        $today = CarbonImmutable::today();
        $daysAhead ??= (int) config('clinic.patient_app.booking_days_ahead');
        $doctorIds = $doctors->modelKeys();

        $schedules = DoctorSchedule::active()
            ->whereIn('doctor_id', $doctorIds)
            ->when($centerId !== null, fn ($query) => $query->where('medical_center_id', $centerId))
            ->orderBy('start_time')
            ->get()
            ->groupBy('doctor_id');

        $shifts = ClinicShift::query()
            ->whereIn('doctor_id', $doctorIds)
            ->whereBetween('shift_date', [$today->toDateString(), $today->addDays($daysAhead)->toDateString()])
            ->with('schedule')
            ->withCount(['visits as booked_count' => fn ($query) => $query->whereNotIn('status', [
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ClinicShift $shift): string => $shift->doctor_id . '|' . $shift->shift_date->toDateString());

        return $doctors->mapWithKeys(function (Doctor $doctor) use ($schedules, $shifts, $today, $daysAhead): array {
            $assignments = $this->activeCenters($doctor);
            $slots = collect();

            for ($offset = 0; $offset <= $daysAhead; $offset++) {
                $date = $today->addDays($offset);
                $dayShifts = $shifts->get($doctor->id . '|' . $date->toDateString(), collect());

                foreach ($schedules->get($doctor->id, collect())->where('day_of_week', $date->dayOfWeek) as $schedule) {
                    $center = $assignments->get($schedule->medical_center_id);

                    if ($center) {
                        $slots->push($this->slot($doctor, $schedule, $center, $date->toDateString(), $dayShifts));
                    }
                }
            }

            return [$doctor->id => $slots];
        });
    }

    private function activeCenters(Doctor $doctor): Collection
    {
        $doctor->loadMissing('medicalCenters');

        return $doctor->medicalCenters
            ->filter(fn (MedicalCenter $center): bool => $center->is_active && (bool) $center->pivot->is_active)
            ->keyBy('id');
    }

    private function slot(Doctor $doctor, DoctorSchedule $schedule, MedicalCenter $center, string $date, Collection $dayShifts): array
    {
        $periodShifts = $dayShifts->filter(fn (ClinicShift $shift): bool => $this->belongsTo($shift, $schedule));
        $shift = $periodShifts->first(fn (ClinicShift $candidate): bool => $candidate->status->isAcceptingQueue());

        // نفس أولوية السقف في ClinicVisitService::bookVisit
        $limitSource = $shift ? $shift->schedule : $schedule;
        $capacity = $limitSource?->max_bookings ?? ($center->pivot->max_daily_bookings !== null ? (int) $center->pivot->max_daily_bookings : null);
        $booked = (int) ($shift?->booked_count ?? 0);
        $remaining = $capacity !== null ? max(0, $capacity - $booked) : null;

        $status = match (true) {
            $schedule->hasEndedOn($date), $shift === null && $periodShifts->isNotEmpty() => 'closed',
            $remaining === 0 => 'full',
            default => 'available',
        };

        return [
            'schedule_id'         => $schedule->id,
            'medical_center_id'   => $schedule->medical_center_id,
            'date'                => $date,
            'label'               => $schedule->shift_label,
            'start_time'          => substr((string) $schedule->start_time, 0, 5),
            'end_time'            => substr((string) $schedule->end_time, 0, 5),
            'status'              => $status,
            'remaining'           => $remaining,
            'expected_entry_time' => $status === 'available' ? $this->expectedEntry($doctor, $schedule, $center, $date, $booked) : null,
        ];
    }

    private function belongsTo(ClinicShift $shift, DoctorSchedule $schedule): bool
    {
        if ((int) $shift->medical_center_id !== (int) $schedule->medical_center_id) {
            return false;
        }

        if ($shift->schedule_id !== null) {
            return $shift->schedule_id === $schedule->id;
        }

        return $shift->scheduled_start_time !== null
            && $shift->scheduled_end_time !== null
            && $shift->scheduled_start_time < $schedule->end_time
            && $shift->scheduled_end_time > $schedule->start_time;
    }

    private function expectedEntry(Doctor $doctor, DoctorSchedule $schedule, MedicalCenter $center, string $date, int $booked): string
    {
        $minutes = (int) ($center->pivot->consultation_minutes ?? $doctor->default_consultation_minutes);
        $expected = CarbonImmutable::parse("{$date} {$schedule->start_time}")->addMinutes($booked * $minutes);
        $latest = CarbonImmutable::parse("{$date} {$schedule->end_time}")->subMinutes($minutes);

        return $expected->max(now())->min($latest)->format('H:i');
    }
}
