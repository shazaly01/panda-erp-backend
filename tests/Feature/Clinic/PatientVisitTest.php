<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

class PatientVisitTest extends ClinicTestCase
{
    private PatientAccount $account;
    private Patient $self;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->self = $this->patient('سارة', $this->account);
    }

    private function book(?DoctorSchedule $schedule = null, array $extra = []): TestResponse
    {
        return $this->as($this->account)->postJson('/api/clinic/patient/visits', array_merge([
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id, 'patient_id' => $this->self->id,
            'schedule_id' => ($schedule ?? $this->morning)->id, 'visit_date' => self::TODAY,
        ], $extra));
    }

    private function live(int $visitId): TestResponse
    {
        return $this->as($this->account)->getJson("/api/clinic/patient/visits/{$visitId}/live")->assertOk();
    }

    #[Test]
    public function patient_books_the_period_they_chose(): void
    {
        $this->staffBook($this->patient())->assertCreated();

        $this->book($this->evening)->assertCreated()
            ->assertJsonPath('data.shift.shift_label', 'مسائية')
            ->assertJsonPath('data.status', 'booked')
            ->assertJsonPath('data.queue_number', 'A-001')
            ->assertJsonMissingPath('data.medical_center.notes')
            ->assertJsonMissingPath('data.shift.notes');
        $this->assertSame(2, ClinicShift::count());
    }

    #[Test]
    public function booking_joins_a_shift_reception_created_manually(): void
    {
        $shift = $this->as($this->receptionist)->postJson('/api/clinic/shifts', [
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id, 'shift_date' => self::TODAY,
            'scheduled_start_time' => '09:30', 'scheduled_end_time' => '12:00',
        ])->assertCreated()->json('data.id');

        $this->book()->assertCreated()->assertJsonPath('data.clinic_shift_id', $shift);
    }

    #[Test]
    public function closed_or_finished_periods_reject_booking_without_creating_a_second_shift(): void
    {
        $this->staffBook($this->patient())->assertCreated();
        ClinicShift::query()->update(['status' => 'closed']);

        $this->book()->assertJsonValidationErrors('schedule_id');
        $this->assertSame(1, ClinicShift::count());

        $this->travelTo(self::TODAY . ' 21:30:00');
        $this->book($this->evening)->assertJsonValidationErrors('schedule_id');
    }

    #[Test]
    public function staff_booking_after_the_morning_closed_opens_the_evening(): void
    {
        $this->staffBook($this->patient())->assertCreated();
        ClinicShift::query()->update(['status' => 'closed']);
        $this->travelTo(self::TODAY . ' 14:00:00');

        $this->staffBook($this->patient())->assertCreated()->assertJsonPath('data.shift.shift_label', 'مسائية');
    }

    #[Test]
    public function reception_cannot_open_a_second_shift_for_the_same_period(): void
    {
        $this->book()->assertCreated();
        $payload = ['medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id, 'shift_date' => self::TODAY];

        $this->as($this->receptionist)->postJson('/api/clinic/shifts', $payload + ['schedule_id' => $this->morning->id])->assertJsonValidationErrors('schedule_id');
        $this->as($this->receptionist)->postJson('/api/clinic/shifts', $payload + ['scheduled_start_time' => '10:00', 'scheduled_end_time' => '11:00'])->assertJsonValidationErrors('schedule_id');
        $this->as($this->receptionist)->postJson('/api/clinic/shifts', $payload + ['schedule_id' => $this->evening->id])->assertCreated();
        $this->as($this->receptionist)->postJson('/api/clinic/shifts', $payload)->assertCreated();
    }

    #[Test]
    public function invalid_choices_are_rejected(): void
    {
        $this->book(null, ['patient_id' => $this->patient('غريب')->id])->assertJsonValidationErrors('patient_id');
        $this->book(null, ['visit_date' => '2027-01-04'])->assertJsonValidationErrors('schedule_id');
        $this->book(null, ['visit_date' => '2027-01-24'])->assertJsonValidationErrors('visit_date');
        $this->book()->assertCreated();
        $this->book()->assertJsonValidationErrors('patient_id');
    }

    #[Test]
    public function live_ticket_counts_people_ahead_and_explains_delays(): void
    {
        $this->travelTo(self::TODAY . ' 09:00:00');
        foreach (['أ', 'ب', 'ج'] as $name) {
            $ids[] = $this->staffBook($this->patient($name))->json('data.id');
        }
        $visit = $this->book()->json('data.id');
        $shift = ClinicShift::firstOrFail();
        $shift->update(['status' => 'active']);

        $this->live($visit)->assertJsonPath('data.ahead_count', 3)->assertJsonPath('data.has_checked_in', false)
            ->assertJsonPath('data.room_number', '3')->assertJsonPath('data.estimated_minutes', ['min' => 25, 'max' => 40])
            ->assertJsonPath('data.delay_reason', null);

        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$visit}/check-in")->assertOk();
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$ids[0]}/call-next")->assertOk();
        $this->live($visit)->assertJsonPath('data.ahead_count', 2)->assertJsonPath('data.has_checked_in', true);

        $this->staffBook($this->patient('طارئ'), ['booking_source' => 'emergency'])->assertCreated();
        $this->live($visit)->assertJsonPath('data.ahead_count', 3)->assertJsonPath('data.delay_reason', 'emergency');

        $shift->update(['status' => 'paused']);
        $this->live($visit)->assertJsonPath('data.delay_reason', 'doctor_paused')->assertJsonPath('data.estimated_minutes', null);
    }

    #[Test]
    public function future_visit_has_no_queue_position(): void
    {
        $visit = $this->book(null, ['visit_date' => '2027-01-10'])->assertCreated()->json('data.id');
        $this->live($visit)->assertJsonPath('data.ahead_count', null)->assertJsonPath('data.estimated_minutes', null);
    }

    #[Test]
    public function patient_cannot_see_another_accounts_ticket(): void
    {
        $visit = $this->book()->json('data.id');
        $this->as($this->account('249900000000'))->getJson("/api/clinic/patient/visits/{$visit}/live")->assertForbidden();
    }

    #[Test]
    public function patient_cancels_only_before_check_in(): void
    {
        $visit = $this->book()->json('data.id');
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$visit}/check-in")->assertOk();
        $this->as($this->account)->postJson("/api/clinic/patient/visits/{$visit}/cancel")->assertJsonValidationErrors('status');

        $other = $this->book($this->evening)->json('data.id');
        $this->as($this->account)->postJson("/api/clinic/patient/visits/{$other}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->as($this->account)->postJson("/api/clinic/patient/visits/{$other}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }
}
