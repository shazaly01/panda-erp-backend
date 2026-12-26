<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Enums\Gender;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientLinkRequest;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;

class PatientLinkRequestTest extends ClinicTestCase
{
    private const TOKEN = 'registration-token-registration-token-registration-token-1234567';

    #[Test]
    public function registering_creates_requests_without_linking_or_telling_the_patient(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912-345 678');
        $this->patient('رقم آخر', phone: '0912345679');
        $this->patient('مرتبط', $this->account('249900000001'), '0912345678');

        $response = $this->register();

        $this->assertSame([$file->id], PatientLinkRequest::pluck('patient_id')->all());
        $this->assertNull($file->fresh()->patient_account_id);
        $this->assertStringNotContainsString('ملف العيادة', $response->getContent());
    }

    #[Test]
    public function approving_the_owner_file_moves_app_visits_and_records_to_it(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();
        $account = PatientAccount::sole();
        $appProfile = $account->selfProfile;
        $visit = $this->staffBook($appProfile)->assertCreated()->json('data.id');
        $record = MedicalRecord::create(['patient_id' => $appProfile->id, 'category' => 'lab', 'record_date' => self::TODAY, 'file_path' => 'x.pdf', 'uploader_role' => 'patient']);

        $this->review('approve', ['relation_type' => 'self'])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame($file->id, Visit::find($visit)->patient_id);
        $this->assertSame($file->id, $record->fresh()->patient_id);
        $this->assertSoftDeleted($appProfile);
        $this->assertSame($file->id, $account->fresh()->selfProfile->id);
        $this->assertSame('ملف العيادة', $file->fresh()->full_name);
        $this->review('approve', ['relation_type' => 'self'])->assertUnprocessable();
    }

    #[Test]
    public function family_member_file_is_linked_beside_the_owner(): void
    {
        $file = $this->patient('الأم', phone: '+249912345678');
        $this->register();

        $this->review('approve', ['relation_type' => 'mother'])->assertOk();

        $this->assertSame('mother', $file->fresh()->relation_type->value);
        $this->assertCount(2, PatientAccount::sole()->patients);
    }

    #[Test]
    public function different_gender_cannot_be_merged_as_the_same_person(): void
    {
        $file = $this->patient('امرأة', phone: '0912345678');
        $file->update(['gender' => Gender::FEMALE]);
        $this->register();

        $this->review('approve', ['relation_type' => 'self'])->assertUnprocessable()->assertJsonValidationErrors('relation_type');

        $this->assertNull($file->fresh()->patient_account_id);
        $this->assertSame(2, Patient::count());
    }

    #[Test]
    public function rejecting_keeps_the_files_separate(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();

        $this->review('reject')->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertNull($file->fresh()->patient_account_id);
        $this->as($this->receptionist)->getJson('/api/clinic/patient-link-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function only_authorised_staff_can_review(): void
    {
        $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();
        $id = PatientLinkRequest::sole()->id;

        $this->as($this->receptionist)->getJson('/api/clinic/patient-link-requests')->assertOk()->assertJsonCount(1, 'data');
        $this->as(User::factory()->create())->getJson('/api/clinic/patient-link-requests')->assertForbidden();
        $this->as(User::factory()->create())->postJson("/api/clinic/patient-link-requests/{$id}/approve", ['relation_type' => 'self'])->assertForbidden();
        $this->as(PatientAccount::sole())->postJson("/api/clinic/patient-link-requests/{$id}/approve", ['relation_type' => 'self'])->assertUnauthorized();
        $this->as($this->receptionist)->postJson("/api/clinic/patient-link-requests/{$id}/approve", ['relation_type' => 'wrong'])
            ->assertUnprocessable()->assertJsonPath('errors.relation_type.0', 'صلة القرابة غير صالحة.');
    }

    #[Test]
    public function file_opened_or_renumbered_later_is_suggested_to_the_account(): void
    {
        $account = $this->account('249912345678');
        $new = $this->as($this->receptionist)->postJson('/api/clinic/patients', ['full_name' => 'الأم', 'gender' => 'female', 'phone' => '0912 345 678'])
            ->assertCreated()->json('data.id');
        $this->assertSame([$new], PatientLinkRequest::where('patient_account_id', $account->id)->pluck('patient_id')->all());

        $this->as($this->receptionist)->putJson("/api/clinic/patients/{$new}", ['phone' => '0999999999'])->assertOk();
        $this->assertSame(0, PatientLinkRequest::count());

        $this->as($this->receptionist)->putJson("/api/clinic/patients/{$new}", ['phone' => '0912345678'])->assertOk();
        $this->assertSame(1, PatientLinkRequest::count());
    }

    #[Test]
    public function mistaken_rejection_can_still_be_linked_but_an_approved_link_is_final(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();
        $this->review('reject')->assertOk();
        $this->as($this->receptionist)->getJson('/api/clinic/patient-link-requests?status=rejected')->assertJsonCount(1, 'data');

        $this->review('approve', ['relation_type' => 'mother'])->assertOk();

        $this->assertNotNull($file->fresh()->patient_account_id);
        $this->review('reject')->assertUnprocessable();
    }

    #[Test]
    public function two_files_waiting_in_the_same_shift_are_not_merged(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();
        $appProfile = PatientAccount::sole()->selfProfile;
        $this->staffBook($file)->assertCreated();
        $duplicate = $this->staffBook($appProfile)->assertCreated()->json('data.id');

        $this->review('approve', ['relation_type' => 'self'])->assertUnprocessable()->assertJsonValidationErrors('relation_type');
        $this->as($this->receptionist)->postJson("/api/clinic/visits/{$duplicate}/cancel")->assertOk();
        $this->review('approve', ['relation_type' => 'self'])->assertOk();
    }

    #[Test]
    public function reception_sees_the_pending_link_on_the_visit_and_the_patient_does_not(): void
    {
        $file = $this->patient('ملف العيادة', phone: '0912345678');
        $this->register();
        $account = PatientAccount::sole();
        $visits = [$this->staffBook($file)->json('data.id'), $this->staffBook($account->selfProfile)->json('data.id')];
        $other = $this->staffBook($this->patient('آخر'))->json('data.id');

        $list = collect($this->as($this->receptionist)->getJson('/api/clinic/visits?all=1&ordered_queue=1')->assertOk()->json('data'))->pluck('has_pending_link', 'id');
        $this->assertSame([true, true, false], [$list[$visits[0]], $list[$visits[1]], $list[$other]]);

        foreach ([$file->id, $account->selfProfile->id] as $patientId) {
            $this->as($this->receptionist)->getJson("/api/clinic/patient-link-requests?for_patient_id={$patientId}")
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.account.profile.gender', 'male');
        }
        $this->as($this->receptionist)->getJson('/api/clinic/patient-link-requests?for_patient_id=' . Visit::find($other)->patient_id)->assertJsonCount(0, 'data');
        $this->assertStringNotContainsString('has_pending_link', $this->as($account)->getJson('/api/clinic/patient/visits')->assertOk()->getContent());

        $this->review('reject')->assertOk();
        $this->assertFalse(collect($this->as($this->receptionist)->getJson('/api/clinic/visits?all=1')->json('data'))->contains('has_pending_link', true));
    }

    private function register(string $phone = '249912345678'): \Illuminate\Testing\TestResponse
    {
        Cache::put('clinic:patient_registration:' . hash('sha256', self::TOKEN), $phone, 600);

        return $this->guest()->postJson('/api/clinic/patient/auth/complete-profile', [
            'registration_token' => self::TOKEN, 'full_name' => 'سارة', 'gender' => 'male',
        ])->assertSuccessful();
    }

    private function review(string $action, array $data = []): \Illuminate\Testing\TestResponse
    {
        $id = PatientLinkRequest::sole()->id;

        return $this->as($this->receptionist)->postJson("/api/clinic/patient-link-requests/{$id}/{$action}", $data);
    }
}
