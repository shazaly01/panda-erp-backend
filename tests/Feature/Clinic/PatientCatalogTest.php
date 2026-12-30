<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Models\ClinicShift;
use PHPUnit\Framework\Attributes\Test;

class PatientCatalogTest extends ClinicTestCase
{
    private const URL = '/api/clinic/patient/catalog';

    private function slots(): \Illuminate\Support\Collection
    {
        return collect($this->guest()->getJson(self::URL . "/doctors/{$this->doctor->id}/availability")->assertOk()->json('data'));
    }

    #[Test]
    public function guest_browses_without_seeing_private_fields(): void
    {
        $doctor = $this->guest()->getJson(self::URL . '/doctors')->assertOk()
            ->assertJsonPath('data.0.full_name', 'د. هدى')
            ->assertJsonPath('data.0.next_available.label', 'صباحية')
            ->json('data.0');

        foreach (['phone', 'email', 'license_number', 'user_id'] as $private) {
            $this->assertArrayNotHasKey($private, $doctor);
        }

        $this->getJson(self::URL . '/centers')->assertOk()->assertJsonMissingPath('data.0.notes')->assertJsonMissingPath('data.0.email');
        $this->getJson(self::URL . '/specialties')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/clinic/patient/profiles')->assertUnauthorized();
    }

    #[Test]
    public function search_covers_names_but_never_the_doctors_phone(): void
    {
        foreach (['هدى' => 1, 'باطن' => 1, 'مركز الاختبار' => 1, 'غير موجود' => 0, (string) $this->doctorUser->phone => 0, '%' => 0] as $term => $count) {
            $this->guest()->getJson(self::URL . '/doctors?search=' . urlencode((string) $term))->assertOk()->assertJsonCount($count, 'data');
        }
    }

    #[Test]
    public function search_unifies_letter_forms_in_both_directions(): void
    {
        $this->doctorUser->update(['full_name' => 'د. رؤى فاطمة الأمين']);
        $this->doctor->specialty->update(['name' => 'أطفال']);
        $this->center->update(['name' => 'مركز الشفاء']);

        foreach (['اطفال', 'أطفال', 'إطفال', 'الامين', 'الأمين', 'روى', 'رؤى', 'رؤي', 'فاطمه', 'فاطمة', 'مركز ألشفاء'] as $term) {
            $this->guest()->getJson(self::URL . '/doctors?search=' . urlencode($term))->assertOk()->assertJsonCount(1, 'data');
        }

        $this->getJson(self::URL . '/doctors?search=' . urlencode('اسنان'))->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function inactive_doctor_and_center_are_hidden(): void
    {
        $this->doctor->medicalCenters()->updateExistingPivot($this->center->id, ['is_active' => false]);
        $this->guest()->getJson(self::URL . '/doctors')->assertJsonCount(0, 'data');
        $this->getJson(self::URL . "/doctors/{$this->doctor->id}")->assertNotFound();
    }

    #[Test]
    public function availability_lists_only_working_days_up_to_a_monthly_follow_up(): void
    {
        $slots = $this->slots();

        $this->assertSame(
            ['2027-01-03', '2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31', '2027-02-07'],
            $slots->pluck('date')->unique()->values()->all()
        );
        $this->assertCount(12, $slots);
        $this->assertSame('09:00', $slots[0]['expected_entry_time']);
        $this->assertNull($slots[0]['remaining']);
    }

    #[Test]
    public function availability_reflects_bookings_capacity_and_closed_periods(): void
    {
        $this->morning->update(['max_bookings' => 1]);
        $this->staffBook($this->patient())->assertCreated();
        $this->assertSame('full', $this->slots()[0]['status']);

        ClinicShift::query()->update(['status' => ShiftStatus::CLOSED->value]);
        $this->assertSame('closed', $this->slots()[0]['status']);

        $this->travelTo(self::TODAY . ' 21:30:00');
        $this->assertSame(['closed', 'closed', 'available'], $this->slots()->take(3)->pluck('status')->all());
    }
}
