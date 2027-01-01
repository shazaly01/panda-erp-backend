<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Database\Seeders\ClinicMedicalTermsSeeder;
use App\Modules\Clinic\Models\MedicalTerm;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Services\SpecialtyCardService;
use App\Modules\Clinic\Support\SpecialtyCardTemplates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** كرت التخصص: أسئلته، إجاباته من الحجز حتى انتهاء الكشف، وقوائم الخيارات. */
class SpecialtyCardTest extends ClinicTestCase
{
    private function card(string $template = 'orthopedics'): array
    {
        app(SpecialtyCardService::class)->applyTemplate($this->doctor->specialty, $template);

        return $this->as($this->doctorUser)->getJson("/api/clinic/specialties/{$this->doctor->specialty_id}/card")->assertOk()->json('data');
    }

    private function field(array $card, string $label): int
    {
        return collect($card['fields'])->firstWhere('label', $label)['id'];
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('Clinic Admin');

        return $admin;
    }

    #[Test]
    public function answers_from_reception_reach_the_doctor_and_neither_erases_the_other(): void
    {
        $card = $this->card();
        [$date, $how, $surgery] = [$this->field($card, 'تاريخ الإصابة'), $this->field($card, 'طريقة الإصابة'), $this->field($card, 'العملية')];

        $visit = $this->staffBook($this->patient(), ['answers' => [
            ['field_id' => $date, 'value' => '1990'], ['field_id' => $how, 'value' => 'حادث سيارة'],
        ]])->assertCreated()->assertJsonCount(2, 'data.answers')->json('data.id');

        $this->as($this->doctorUser)->patchJson("/api/clinic/visits/{$visit}", ['answers' => [['field_id' => $surgery, 'value' => 'مسمار نخاعي (يمين)']]])->assertOk();
        $this->as($this->doctorUser)->patchJson("/api/clinic/visits/{$visit}", ['diagnosis' => 'كسر في الساق (يمين)'])->assertOk();
        $this->as($this->receptionist)->patchJson("/api/clinic/visits/{$visit}", ['answers' => [['field_id' => $date, 'value' => '2026-10']]])
            ->assertOk()
            ->assertJsonPath('data.diagnosis', 'كسر في الساق (يمين)')
            ->assertJsonPath('data.answers.0.value', '2026-10')
            ->assertJsonPath('data.answers.1.value', 'حادث سيارة')
            ->assertJsonPath('data.answers.2.value', 'مسمار نخاعي (يمين)');

        $this->as($this->receptionist)->patchJson("/api/clinic/visits/{$visit}", ['answers' => [['field_id' => $how, 'value' => null]]])
            ->assertOk()->assertJsonCount(2, 'data.answers');

        $queue = $this->as($this->doctorUser)->getJson('/api/clinic/visits?ordered_queue=1&all=1')->assertOk();
        $this->assertCount(2, $queue->json('data.0.answers'));
    }

    #[Test]
    public function what_the_doctor_saved_survives_when_reception_presses_next(): void
    {
        $this->card();
        $visit = $this->staffBook($this->patient())->json('data');
        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$visit['id']}/call-next")->assertOk();
        $this->as($this->doctorUser)->patchJson("/api/clinic/visits/{$visit['id']}", ['diagnosis' => 'كسر في الساق (يسار)، كدمة'])->assertOk();

        $this->as($this->receptionist)->postJson("/api/clinic/shifts/{$visit['clinic_shift_id']}/next", ['current_visit_id' => $visit['id']])
            ->assertOk()->assertJsonPath('data.finished.diagnosis', 'كسر في الساق (يسار)، كدمة');

        $this->assertSame(1, MedicalTerm::where('name', 'كسر في الساق')->value('usage_count'));

        // الطبيب تذكّر شيئاً بعد خروج المريض
        $this->as($this->doctorUser)->patchJson("/api/clinic/visits/{$visit['id']}", ['diagnosis' => 'كسر في الفخذ'])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.diagnosis', 'كسر في الفخذ');
    }

    #[Test]
    public function pregnancy_age_and_due_date_follow_the_visit_day(): void
    {
        $field = $this->field($this->card('obgyn'), 'الحمل وآخر دورة');
        $visit = $this->staffBook($this->patient(), ['answers' => [
            ['field_id' => $field, 'value' => ['status' => 'pregnant', 'lmp' => '2026-07-16', 'is_approximate' => false]],
        ]])->assertCreated()
            ->assertJsonPath('data.answers.0.pregnancy', ['weeks' => 24, 'days' => 3, 'due_date' => '2027-04-22', 'needs_review' => false])
            ->json('data.id');

        $save = fn (array $value) => $this->as($this->receptionist)->patchJson("/api/clinic/visits/{$visit}", ['answers' => [['field_id' => $field, 'value' => $value]]]);

        $save(['status' => 'trying', 'lmp' => '2026-12-20'])->assertOk()->assertJsonPath('data.answers.0.pregnancy', null);
        $save(['status' => 'pregnant', 'lmp' => '2025-12-20'])->assertOk()->assertJsonPath('data.answers.0.pregnancy.needs_review', true);
        $save(['status' => 'pregnant', 'lmp' => '2027-02-01'])->assertUnprocessable();
        $save(['status' => 'pregnant', 'lmp' => '2026'])->assertUnprocessable();
        $save(['status' => 'unknown'])->assertUnprocessable();
    }

    #[Test]
    #[DataProvider('dates')]
    public function injury_date_accepts_what_the_patient_remembers(string $date, bool $isAccepted): void
    {
        $field = $this->field($this->card(), 'تاريخ الإصابة');

        $this->staffBook($this->patient(), ['answers' => [['field_id' => $field, 'value' => $date]]])
            ->assertStatus($isAccepted ? 201 : 422);
    }

    public static function dates(): array
    {
        return [
            'سنة' => ['1990', true], 'سنة وشهر' => ['2026-10', true], 'اليوم' => [self::TODAY, true],
            'غداً' => ['2027-01-04', false], 'شهر قادم' => ['2027-02', false], 'شهر خطأ' => ['2026-13', false],
            'يوم خطأ' => ['2026-02-30', false], 'كلام' => ['من زمان', false],
        ];
    }

    #[Test]
    public function question_from_another_specialty_is_rejected_and_nothing_is_booked(): void
    {
        $other = Specialty::create(['code' => 'S-2', 'name' => 'أخرى'])->fields()
            ->create(['label' => 'سؤال', 'type' => 'text', 'filled_by' => 'reception']);

        $this->staffBook($this->patient(), ['answers' => [['field_id' => $other->id, 'value' => 'نص']]])->assertUnprocessable();
        $this->assertDatabaseCount('clinic_visits', 0);
    }

    #[Test]
    public function patient_app_sees_the_diagnosis_only_after_the_visit_and_never_the_card(): void
    {
        $account = $this->account();
        $field = $this->field($this->card(), 'طريقة الإصابة');
        $visit = $this->staffBook($this->patient('سارة', $account), ['answers' => [['field_id' => $field, 'value' => 'ضرب']]])->json('data.id');
        $this->as($this->doctorUser)->patchJson("/api/clinic/visits/{$visit}", ['diagnosis' => 'كدمة'])->assertOk();

        $this->as($account)->getJson("/api/clinic/patient/visits/{$visit}")
            ->assertOk()->assertJsonPath('data.diagnosis', null)->assertJsonMissingPath('data.answers');

        $this->as($this->doctorUser)->postJson("/api/clinic/visits/{$visit}/complete")->assertOk();

        foreach (["visits/{$visit}", 'visits'] as $path) {
            $this->assertStringNotContainsString('"answers"', $this->as($account)->getJson("/api/clinic/patient/{$path}")->assertOk()->content());
        }
        $this->as($account)->getJson("/api/clinic/patient/visits/{$visit}")->assertJsonPath('data.diagnosis', 'كدمة');
    }

    #[Test]
    public function staff_add_a_missing_choice_once_and_only_the_manager_edits_lists(): void
    {
        $this->card();
        $add = fn (string $name) => $this->as($this->doctorUser)->postJson('/api/clinic/medical-terms', [
            'category' => 'complaint', 'specialty_id' => $this->doctor->specialty_id, 'name' => $name,
        ]);

        $id = $add('ألم في الأصبع')->assertCreated()->assertJsonPath('data.usage_count', 0)->json('data.id');
        $add('الم  في الاصبع')->assertCreated()->assertJsonPath('data.id', $id);
        $add('ألم، تورم')->assertUnprocessable();

        $this->as($this->doctorUser)->putJson("/api/clinic/medical-terms/{$id}", ['name' => 'آخر'])->assertForbidden();
        $this->as($this->receptionist)->deleteJson("/api/clinic/medical-terms/{$id}")->assertForbidden();
        $this->as($this->doctorUser)->postJson("/api/clinic/specialties/{$this->doctor->specialty_id}/fields", ['label' => 'س', 'type' => 'text', 'filled_by' => 'doctor'])->assertForbidden();
        $this->as($this->admin())->putJson("/api/clinic/medical-terms/{$id}", ['name' => 'ألم في أصبع اليد', 'has_side' => true])->assertOk()->assertJsonPath('data.has_side', true);
        $this->as($this->admin())->deleteJson("/api/clinic/medical-terms/{$id}")->assertOk();
    }

    #[Test]
    public function manager_builds_a_card_and_a_removed_question_stays_in_old_visits(): void
    {
        $admin = $this->admin();
        $base = "/api/clinic/specialties/{$this->doctor->specialty_id}";

        $fields = $this->as($admin)->postJson("{$base}/fields", ['label' => 'المهنة', 'type' => 'choice', 'filled_by' => 'reception'])->assertOk()->json('data.fields');
        $this->as($admin)->postJson('/api/clinic/medical-terms', ['category' => 'field', 'specialty_field_id' => $fields[0]['id'], 'name' => 'مزارع'])->assertCreated();
        $visit = $this->staffBook($this->patient(), ['answers' => [['field_id' => $fields[0]['id'], 'value' => 'مزارع']]])->json('data.id');

        $this->as($admin)->deleteJson("/api/clinic/specialty-fields/{$fields[0]['id']}")->assertOk()->assertJsonCount(0, 'data.fields');
        $this->as($this->doctorUser)->getJson("/api/clinic/visits/{$visit}")->assertOk()
            ->assertJsonPath('data.answers.0.label', 'المهنة')->assertJsonPath('data.answers.0.value', 'مزارع');
    }

    #[Test]
    public function templates_can_be_applied_twice_without_duplicates(): void
    {
        foreach (array_keys(SpecialtyCardTemplates::all()) as $key) {
            $specialty = Specialty::create(['code' => $key, 'name' => $key]);
            app(SpecialtyCardService::class)->applyTemplate($specialty, $key);
            $counts = [$specialty->fields()->count(), MedicalTerm::where('specialty_id', $specialty->id)->count()];
            app(SpecialtyCardService::class)->applyTemplate($specialty, $key);

            $this->assertSame($counts, [$specialty->fields()->count(), MedicalTerm::where('specialty_id', $specialty->id)->count()]);
            $this->assertSame(0, MedicalTerm::where('specialty_id', $specialty->id)->where('name', 'like', '%،%')->count());
        }
    }

    #[Test]
    public function general_lists_are_ready_and_reseeding_keeps_the_managers_deletions(): void
    {
        $card = $this->as($this->receptionist)->getJson("/api/clinic/specialties/{$this->doctor->specialty_id}/card")->assertOk()->assertJsonPath('data.fields', [])->json('data');
        $this->assertContains('ضغط', array_column($card['chronic'], 'name'));
        $this->assertContains('حساسية بنسلين', array_column($card['alert'], 'name'));

        MedicalTerm::where('name', 'ضغط')->delete();
        $this->seed(ClinicMedicalTermsSeeder::class);
        $this->assertSame(0, MedicalTerm::where('name', 'ضغط')->count());
    }

    #[Test]
    public function age_is_stored_as_approximate_until_the_real_birth_date_is_known(): void
    {
        $patient = $this->as($this->receptionist)->postJson('/api/clinic/patients', [
            'full_name' => 'أحمد', 'gender' => 'male', 'birth_date' => '1993-01-03', 'birth_date_is_approximate' => true,
        ])->assertCreated()->assertJsonPath('data.age', 34)->assertJsonPath('data.birth_date_is_approximate', true)->json('data.id');

        $update = fn (array $data) => $this->as($this->receptionist)->putJson("/api/clinic/patients/{$patient}", $data)->assertOk();

        $update(['birth_date' => '1993-01-03'])->assertJsonPath('data.birth_date_is_approximate', true);
        $update(['birth_date' => '1992-05-20'])->assertJsonPath('data.birth_date_is_approximate', false);
    }
}
