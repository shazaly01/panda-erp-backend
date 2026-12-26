<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

/**
 * الاستقبال يحجز ليوم قادم ويغيّر الموعد من الهاتف، ومن حجز ولم يحضر لا يبقى معلقاً.
 */
class ReceptionAppointmentsTest extends ClinicTestCase
{
    private const NEXT_WEEK = '2027-01-10';

    #[Test]
    public function reception_sees_ninety_days_and_the_app_stays_at_fourteen(): void
    {
        $url = "doctors/{$this->doctor->id}/availability?medical_center_id={$this->center->id}";

        $staff = $this->as($this->receptionist)->getJson("/api/clinic/{$url}")->assertOk()->json('data');
        $app = $this->guest()->getJson("/api/clinic/patient/catalog/{$url}")->assertOk()->json('data');

        $this->assertSame('2027-04-03', now()->addDays(90)->toDateString());
        $this->assertSame('2027-03-28', end($staff)['date']);
        $this->assertSame('2027-01-17', end($app)['date']);
        $this->as(User::factory()->create())->getJson("/api/clinic/{$url}")->assertForbidden();
    }

    #[Test]
    public function later_day_needs_a_period_and_never_opens_a_shift_that_starts_now(): void
    {
        $patient = $this->patient();

        $this->staffBook($patient, ['visit_date' => self::NEXT_WEEK])->assertUnprocessable()->assertJsonValidationErrors('schedule_id');
        $this->staffBook($patient, ['visit_date' => '2027-01-11', 'schedule_id' => $this->morning->id])->assertUnprocessable();
        $this->staffBook($patient, ['visit_date' => '2027-04-04', 'schedule_id' => $this->morning->id])->assertUnprocessable()->assertJsonValidationErrors('visit_date');
        $this->assertSame(0, ClinicShift::count());

        $this->book($patient, self::NEXT_WEEK, $this->evening->id)->assertCreated()
            ->assertJsonPath('data.status', 'booked')
            ->assertJsonPath('data.booking_source', 'reception')
            ->assertJsonPath('data.queue_number', 'R-001')
            ->assertJsonPath('data.shift.schedule_id', $this->evening->id)
            ->assertJsonPath('data.shift.status', 'scheduled');
    }

    #[Test]
    public function staff_booking_is_never_recorded_as_an_app_booking(): void
    {
        $this->staffBook($this->patient(), ['booking_source' => 'app'])->assertCreated()
            ->assertJsonPath('data.booking_source', 'reception')->assertJsonPath('data.status', 'booked');
    }

    #[Test]
    public function moving_keeps_the_same_visit_and_queue_numbers_stay_unique(): void
    {
        [$first, $second] = [$this->booked('أ'), $this->booked('ب')];

        $this->move($first, self::NEXT_WEEK, $this->evening->id)->assertOk()
            ->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.visit_date', self::NEXT_WEEK)
            ->assertJsonPath('data.queue_number', 'R-001');
        $third = $this->booked('ج');

        $this->assertSame('R-002', Visit::find($second)->queue_number);
        $this->assertSame('R-003', Visit::find($third)->queue_number);

        // ضغطة مكررة
        $this->move($first, self::NEXT_WEEK, $this->evening->id)->assertOk()->assertJsonPath('data.queue_number', 'R-001');
        $this->assertSame(3, Visit::count());
    }

    #[Test]
    public function failed_move_keeps_the_old_appointment(): void
    {
        $this->evening->update(['max_bookings' => 1]);
        $visit = $this->booked('أ');
        $this->book($this->patient('ب'), self::NEXT_WEEK, $this->evening->id)->assertCreated();
        $before = Visit::find($visit)->only(['clinic_shift_id', 'queue_number', 'status', 'visit_date']);

        $this->move($visit, self::NEXT_WEEK, $this->evening->id)->assertUnprocessable()->assertJsonValidationErrors('clinic_shift_id');

        $this->assertEquals($before, Visit::find($visit)->only(array_keys($before)));
    }

    #[Test]
    public function patient_already_booked_there_or_already_arrived_cannot_be_moved(): void
    {
        $patient = $this->patient('أ');
        $visit = $this->book($patient, self::TODAY, $this->morning->id)->json('data.id');
        $this->book($patient, self::NEXT_WEEK, $this->morning->id)->assertCreated();
        $this->move($visit, self::NEXT_WEEK, $this->morning->id)->assertUnprocessable()->assertJsonValidationErrors('patient_id');

        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$visit}/check-in")->assertOk();
        $this->move($visit, self::NEXT_WEEK, $this->evening->id)->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$visit}/move", [])->assertUnprocessable();
        $this->as(User::factory()->create())->postJson("/api/clinic/visits/{$visit}/move", [
            'doctor_id' => $this->doctor->id, 'schedule_id' => $this->evening->id, 'visit_date' => self::NEXT_WEEK,
        ])->assertForbidden();
    }

    #[Test]
    public function closing_the_shift_marks_who_never_entered_as_no_show(): void
    {
        [$booked, $late, $done] = [$this->booked('أ'), $this->booked('ب'), $this->booked('ج')];
        foreach (["visits/{$late}/check-in", "visits/{$late}/skip-late", "visits/{$done}/check-in", "visits/{$done}/call-next", "visits/{$done}/complete"] as $path) {
            $this->as($this->receptionist)->postJson("/api/clinic/{$path}")->assertOk();
        }

        $this->as($this->receptionist)->postJson('/api/clinic/shifts/' . Visit::find($booked)->clinic_shift_id . '/close')->assertOk();

        $this->assertSame('no_show', Visit::find($booked)->status->value);
        $this->assertSame('no_show', Visit::find($late)->status->value);
        $this->assertSame('completed', Visit::find($done)->status->value);
    }

    #[Test]
    public function deleting_the_app_account_keeps_what_reception_booked(): void
    {
        $account = $this->account();
        $patient = $this->patient('سارة', $account);
        $byReception = $this->book($patient, self::NEXT_WEEK, $this->morning->id)->json('data.id');
        $oldStyle = $this->book($patient, self::NEXT_WEEK, $this->evening->id)->json('data.id');
        Visit::whereKey($oldStyle)->update(['booking_source' => 'app']);

        $this->as($account)->deleteJson('/api/clinic/patient/auth/account')->assertOk();

        $this->assertSame('booked', Visit::find($byReception)->status->value);
        $this->assertSame('booked', Visit::find($oldStyle)->status->value);
    }

    private function book($patient, string $date, int $scheduleId): TestResponse
    {
        return $this->staffBook($patient, ['visit_date' => $date, 'schedule_id' => $scheduleId, 'booking_source' => 'reception']);
    }

    private function booked(string $name): int
    {
        return $this->book($this->patient($name), self::TODAY, $this->morning->id)->assertCreated()->json('data.id');
    }

    private function move(int $visitId, string $date, int $scheduleId): TestResponse
    {
        return $this->as($this->receptionist)->postJson("/api/clinic/visits/{$visitId}/move", [
            'doctor_id' => $this->doctor->id, 'visit_date' => $date, 'schedule_id' => $scheduleId,
        ]);
    }
}
