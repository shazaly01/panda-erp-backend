<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

/**
 * الاستقبال يدير الدور وحده من التاب: «التالي»، «لم يدخل»، «ذهب للفحص»، و«صوّر الكرت».
 */
class ReceptionDeskTest extends ClinicTestCase
{
    #[Test]
    public function reception_runs_the_whole_queue_without_the_doctor(): void
    {
        [$first, $second] = $this->waiting('أ', 'ب');

        $this->next(null)->assertOk()->assertJsonPath('data.finished', null)->assertJsonPath('data.called.id', $first);
        $this->next($first)->assertOk()->assertJsonPath('data.finished.status', 'completed')->assertJsonPath('data.called.id', $second);
        $this->next($second)->assertOk()->assertJsonPath('data.finished.id', $second)->assertJsonPath('data.called', null);
        $this->next(null)->assertUnprocessable();

        $this->assertSame(2, Visit::where('status', VisitStatus::COMPLETED->value)->whereNotNull('exited_at')->count());
        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$this->shiftId()}/close")->assertOk();
    }

    #[Test]
    public function repeated_tap_never_skips_a_patient(): void
    {
        [$first, $second, $third] = $this->waiting('أ', 'ب', 'ج');
        $this->next(null)->assertOk();

        $this->next($first)->assertOk();
        $this->next($first)->assertUnprocessable()->assertJsonValidationErrors('current_visit_id');
        $this->next(null)->assertUnprocessable()->assertJsonValidationErrors('current_visit_id');

        $this->assertStatuses([$first => 'completed', $second => 'in_consultation', $third => 'waiting']);
    }

    #[Test]
    public function current_patient_must_always_be_sent(): void
    {
        $this->waiting('أ');

        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$this->shiftId()}/next")
            ->assertUnprocessable()->assertJsonValidationErrors('current_visit_id');
    }

    #[Test]
    public function paused_shift_lets_the_patient_out_but_calls_no_one(): void
    {
        [$first, $second] = $this->waiting('أ', 'ب');
        $this->next(null)->assertOk();
        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$this->shiftId()}/pause")->assertOk();

        $this->next($first)->assertOk()->assertJsonPath('data.called', null);
        $this->next(null)->assertUnprocessable();

        $this->assertStatuses([$first => 'completed', $second => 'waiting']);
    }

    #[Test]
    public function called_patient_who_never_entered_can_return_later(): void
    {
        [$first, $second] = $this->waiting('أ', 'ب');
        $this->next(null)->assertOk();

        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/skip-late")->assertOk()
            ->assertJsonPath('data.status', 'skipped_late')->assertJsonPath('data.entered_at', null);

        $this->next(null)->assertOk()->assertJsonPath('data.called.id', $second);
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/check-in")->assertOk();
        $this->next($second)->assertOk()->assertJsonPath('data.called.id', $first);
    }

    #[Test]
    public function patient_back_from_the_lab_enters_before_the_others(): void
    {
        [$first, $second, $third] = $this->waiting('أ', 'ب', 'ج');
        $this->next(null)->assertOk();
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/send-to-lab")->assertOk();
        $this->next(null)->assertOk()->assertJsonPath('data.called.id', $second);
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$first}/ready-for-review")->assertOk();

        $this->next($second)->assertOk()->assertJsonPath('data.called.id', $first);
        $this->assertStatuses([$third => 'waiting']);
    }

    #[Test]
    public function next_needs_both_permissions_and_the_same_center(): void
    {
        $this->waiting('أ');
        $labTech = User::factory()->create();
        $labTech->assignRole('Lab Tech');
        $stranger = User::factory()->create();
        $stranger->assignRole('Receptionist');

        $this->next(null, $labTech)->assertForbidden();
        $this->next(null, $stranger)->assertForbidden();
    }

    #[Test]
    public function finished_visit_stays_in_the_missing_list_until_its_card_is_saved(): void
    {
        Storage::fake('private');
        [$first] = $this->waiting('أ', 'ب');
        $this->assertSame([], $this->missingCards());

        $this->next(null)->assertOk();
        $this->next($first)->assertOk();
        $this->assertSame([$first], $this->missingCards());

        // نتيجة تحليل مرفوعة للزيارة نفسها ليست كرتاً
        $this->upload($this->receptionist, $first, 'lab')->assertCreated();
        $this->assertSame([$first], $this->missingCards());

        $this->upload($this->receptionist, $first)->assertCreated()->assertJsonPath('data.category_label', 'كرت الزيارة');
        $this->assertSame([], $this->missingCards());
    }

    #[Test]
    public function visit_with_a_typed_diagnosis_needs_no_card(): void
    {
        [$first] = $this->waiting('أ');
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/call-next")->assertOk();
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$first}/complete", ['diagnosis' => 'سليم'])->assertOk();

        $this->assertSame([], $this->missingCards());
    }

    #[Test]
    public function patient_never_sees_the_card_but_staff_do(): void
    {
        Storage::fake('private');
        $account = $this->account();
        $patient = $this->patient('سارة', $account);
        $visit = $this->staffBook($patient)->assertCreated()->json('data.id');
        $this->next(null)->assertOk();
        $this->next($visit)->assertOk();
        $lab = $this->upload($this->receptionist, $visit, 'lab')->assertCreated()->json('data.id');
        $card = $this->upload($this->receptionist, $visit)->assertCreated()->json('data.id');

        $app = '/api/clinic/patient';
        $this->as($account)->getJson("{$app}/medical-records")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $lab);
        $this->getJson("{$app}/medical-records?category=visit_card")->assertOk()->assertJsonCount(0, 'data');
        foreach (['', '/preview', '/download'] as $path) {
            $this->getJson("{$app}/medical-records/{$card}{$path}")->assertForbidden();
        }
        $this->getJson("{$app}/visits")->assertOk()->assertJsonPath('data.0.medical_records_count', 1);
        $this->getJson("{$app}/visits/{$visit}")->assertOk()->assertJsonCount(1, 'data.medical_records');
        $this->getJson("{$app}/profiles")->assertOk()->assertJsonPath('data.0.records_count', 1);
        $this->getJson("{$app}/profiles/{$patient->id}")->assertOk()->assertJsonPath('data.records_count', 1);
        $this->getJson("{$app}/profiles/{$patient->id}/history")->assertOk()
            ->assertJsonCount(1, 'data.medical_records')->assertJsonCount(1, 'data.visits.0.medical_records');

        $this->as($this->doctorUser)->getJson("/api/clinic/patients/{$patient->id}/history")->assertOk()->assertJsonCount(2, 'data.medical_records');
        $this->getJson("/api/clinic/medical-records/{$card}/preview")->assertOk();
    }

    #[Test]
    public function card_is_uploaded_by_staff_only_and_always_for_a_visit(): void
    {
        Storage::fake('private');
        $account = $this->account();
        $visit = $this->staffBook($this->patient('سارة', $account))->assertCreated()->json('data.id');

        $this->upload($account, $visit)->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->upload($this->receptionist, $visit, 'visit_card', ['visit_id' => null])->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->assertSame(0, MedicalRecord::count());
    }

    /** @return array<int, int> */
    private function waiting(string ...$names): array
    {
        return array_map(fn (string $name): int => $this->staffBook($this->patient($name))->assertCreated()->json('data.id'), $names);
    }

    private function shiftId(): int
    {
        return ClinicShift::sole()->id;
    }

    private function next(?int $current, ?User $actor = null): TestResponse
    {
        return $this->as($actor ?? $this->receptionist)->postJson("/api/clinic/shifts/{$this->shiftId()}/next", ['current_visit_id' => $current]);
    }

    private function missingCards(): array
    {
        return collect($this->as($this->receptionist)->getJson('/api/clinic/visits?missing_card=1&all=1&from_date=' . self::TODAY)->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    private function upload($actor, int $visitId, string $category = 'visit_card', array $extra = []): TestResponse
    {
        $prefix = $actor instanceof User ? '/api/clinic' : '/api/clinic/patient';

        return $this->as($actor)->postJson("{$prefix}/medical-records", array_merge([
            'patient_id' => Visit::findOrFail($visitId)->patient_id, 'visit_id' => $visitId, 'category' => $category,
            'record_date' => self::TODAY, 'file' => UploadedFile::fake()->create('card.jpg', 200, 'image/jpeg'),
        ], $extra));
    }

    private function assertStatuses(array $expected): void
    {
        $actual = DB::table('clinic_visits')->whereIn('id', array_keys($expected))->pluck('status', 'id')->all();
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }
}
