<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Models\ClinicShift;
use PHPUnit\Framework\Attributes\Test;

/**
 * يثبّت دورة عمل الطاقم (استقبال، طبيب، معمل) حتى لا تتأثر بإضافات تطبيق المريض.
 */
class StaffQueueTest extends ClinicTestCase
{
    #[Test]
    public function walk_in_goes_straight_to_the_waiting_queue(): void
    {
        $this->staffBook($this->patient())
            ->assertCreated()
            ->assertJsonPath('data.status', 'waiting')
            ->assertJsonPath('data.queue_number', 'W-001')
            ->assertJsonPath('data.shift.shift_label', 'صباحية');
    }

    #[Test]
    public function reception_books_into_the_selected_shift(): void
    {
        $evening = $this->as($this->receptionist)->postJson('/api/clinic/shifts', [
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id,
            'schedule_id' => $this->evening->id, 'shift_date' => self::TODAY,
        ])->assertCreated()->json('data.id');

        $this->staffBook($this->patient(), ['clinic_shift_id' => $evening])
            ->assertCreated()->assertJsonPath('data.clinic_shift_id', $evening);
    }

    #[Test]
    public function emergency_is_placed_before_waiting_patients(): void
    {
        $this->staffBook($this->patient('أ'))->assertCreated();
        $this->staffBook($this->patient('ب'))->assertCreated();
        $this->staffBook($this->patient('طارئ'), ['booking_source' => 'emergency'])->assertCreated();

        $names = collect($this->as($this->receptionist)->getJson('/api/clinic/visits?ordered_queue=1&all=1')->json('data'))
            ->pluck('patient.full_name')->all();

        $this->assertSame(['طارئ', 'أ', 'ب'], $names);
    }

    #[Test]
    public function full_visit_cycle_through_the_lab_works(): void
    {
        $first = $this->staffBook($this->patient('أ'))->json('data.id');
        $second = $this->staffBook($this->patient('ب'))->json('data.id');

        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/call-next")->assertOk()->assertJsonPath('data.status', 'in_consultation');
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$second}/call-next")->assertUnprocessable();
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/send-to-lab")->assertOk()->assertJsonPath('data.status', 'pending_lab');
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/ready-for-review")->assertOk()->assertJsonPath('data.status', 'ready_for_review');

        $queue = collect($this->as($this->receptionist)->getJson('/api/clinic/visits?active_queue=1&all=1')->json('data'))->pluck('id')->all();
        $this->assertSame([$first, $second], $queue);

        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/call-next")->assertOk();
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/complete", ['diagnosis' => 'سليم'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
    }

    #[Test]
    public function staff_can_cancel_a_waiting_visit_and_late_patient_returns_to_the_end(): void
    {
        $first = $this->staffBook($this->patient('أ'))->json('data.id');
        $this->staffBook($this->patient('ب'))->assertCreated();

        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/skip-late")->assertOk();
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/check-in")->assertOk()->assertJsonPath('data.status', 'waiting');

        $queue = collect($this->as($this->receptionist)->getJson('/api/clinic/visits?active_queue=1&all=1')->json('data'))->pluck('id');
        $this->assertSame($first, $queue->last());

        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    #[Test]
    public function shift_can_be_opened_paused_and_closed(): void
    {
        $this->staffBook($this->patient())->assertCreated();
        $shift = ClinicShift::firstOrFail();

        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$shift->id}/open")->assertOk()->assertJsonPath('data.status', 'active');
        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$shift->id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$shift->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
    }
}
