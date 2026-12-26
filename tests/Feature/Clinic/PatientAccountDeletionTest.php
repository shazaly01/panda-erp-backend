<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientDevice;
use App\Modules\Clinic\Models\PatientLinkRequest;
use App\Modules\Clinic\Models\PatientNotification;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Services\ClinicVisitService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class PatientAccountDeletionTest extends ClinicTestCase
{
    private const URL = '/api/clinic/patient/auth/account';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    #[Test]
    public function deleting_removes_the_account_with_its_sessions_devices_and_notifications(): void
    {
        $account = $this->account();
        $this->patient('سارة', $account);
        $account->createToken('هاتف آخر');
        PatientDevice::create(['patient_account_id' => $account->id, 'fcm_token' => 'x', 'platform' => 'android']);
        PatientNotification::create(['patient_account_id' => $account->id, 'type' => 'reminder', 'dedupe_key' => 'k']);
        $other = $this->account('249900000001');
        $otherFile = $this->patient('مريض آخر', $other);
        $other->createToken('هاتفه');

        $this->as($account)->deleteJson(self::URL)->assertOk()->assertJsonPath('message', 'تم حذف حسابك نهائياً.');

        $this->assertSame([$other->id], PatientAccount::withTrashed()->pluck('id')->all());
        $this->assertSame([$otherFile->id], Patient::withTrashed()->pluck('id')->all());
        $this->assertSame([$other->id], DB::table('personal_access_tokens')->where('tokenable_type', PatientAccount::class)->pluck('tokenable_id')->all());
        $this->assertDatabaseCount('clinic_patient_devices', 0);
        $this->assertDatabaseCount('clinic_patient_notifications', 0);

        // الجلسة نفسها لم تعد تعمل
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/clinic/patient/auth/me')->assertUnauthorized();
    }

    #[Test]
    public function only_upcoming_app_bookings_are_cancelled(): void
    {
        $account = $this->account();
        $patient = $this->patient('سارة', $account);
        $today = $this->appVisit($patient, $account, self::TODAY);
        $confirmed = $this->appVisit($patient, $account, '2027-01-10', VisitStatus::CONFIRMED);
        $waiting = $this->appVisit($patient, $account, '2027-01-17', VisitStatus::WAITING);
        $old = $this->appVisit($patient, $account, '2026-12-27');
        $byReception = $this->appVisit($patient, $account, '2027-01-24');
        $byReception->update(['booking_source' => BookingSource::WALK_IN]);

        $this->as($account)->deleteJson(self::URL)->assertOk();

        foreach ([$today, $confirmed] as $visit) {
            $this->assertSame(VisitStatus::CANCELLED, $visit->fresh()->status);
            $this->assertSame('حذف المريض حسابه من التطبيق.', $visit->fresh()->cancelled_reason);
        }
        $this->assertSame(VisitStatus::WAITING, $waiting->fresh()->status);
        $this->assertSame(VisitStatus::BOOKED, $old->fresh()->status);
        $this->assertSame(VisitStatus::BOOKED, $byReception->fresh()->status);
        $this->assertNull($waiting->fresh()->booked_by_account_id);
    }

    #[Test]
    public function files_used_by_the_clinic_stay_and_unused_ones_are_deleted(): void
    {
        $account = $this->account();
        $visited = $this->patient('له زيارة', $account);
        $this->appVisit($visited, $account, '2026-12-27', VisitStatus::COMPLETED);
        $documented = $this->patient('له مستند معتمد', $account);
        $this->record($documented, null, 'approved');
        $openedByStaff = $this->patient('فتحه الاستقبال', $account);
        $openedByStaff->update(['created_by_user_id' => $this->receptionist->id]);
        $linked = $this->patient('ربطه الاستقبال', $account);
        PatientLinkRequest::create(['patient_account_id' => $account->id, 'patient_id' => $linked->id, 'status' => PatientLinkRequest::APPROVED]);
        $unused = $this->patient('لم يُستخدم', $account);
        $absorbed = $this->patient('دُمج في ملف آخر', $account);
        $absorbed->delete();

        $this->as($account)->deleteJson(self::URL)->assertOk();

        $kept = [$visited, $documented, $openedByStaff, $linked];
        $this->assertSame(array_map(fn (Patient $patient): int => $patient->id, $kept), Patient::withTrashed()->orderBy('id')->pluck('id')->all());
        foreach ($kept as $patient) {
            $this->assertNull($patient->fresh()->patient_account_id);
        }
        $this->assertNull(Patient::withTrashed()->find($unused->id));

        // الاستقبال يفتح الملف كالمعتاد
        $this->as($this->receptionist)->getJson("/api/clinic/patients/{$visited->id}")
            ->assertOk()->assertJsonPath('data.has_app_account', false);
    }

    #[Test]
    public function unapproved_uploads_are_erased_with_their_files(): void
    {
        $account = $this->account();
        $patient = $this->patient('سارة', $account);
        $this->appVisit($patient, $account, '2026-12-27', VisitStatus::COMPLETED);
        $pending = $this->record($patient, $account, 'pending');
        $rejected = $this->record($patient, $account, 'rejected');
        $removedEarlier = $this->record($patient, $account, 'pending');
        $removedEarlier->delete();
        $approved = $this->record($patient, $account, 'approved');
        $byClinic = $this->record($patient, null, 'approved');

        $this->as($account)->deleteJson(self::URL)->assertOk();

        $this->assertSame([$approved->id, $byClinic->id], MedicalRecord::withTrashed()->orderBy('id')->pluck('id')->all());
        $this->assertNull($approved->fresh()->uploaded_by_account_id);
        foreach ([$pending, $rejected, $removedEarlier] as $record) {
            Storage::disk('private')->assertMissing($record->file_path);
        }
        Storage::disk('private')->assertExists([$approved->file_path, $byClinic->file_path]);
    }

    #[Test]
    public function nothing_changes_when_deletion_fails_midway(): void
    {
        $account = $this->account();
        $patient = $this->patient('سارة', $account);
        $visit = $this->appVisit($patient, $account, '2027-01-10');
        $record = $this->record($patient, $account, 'pending');
        PatientAccount::deleting(fn () => throw new RuntimeException('انقطع'));

        $this->as($account)->deleteJson(self::URL)->assertServerError();

        $this->assertSame(VisitStatus::BOOKED, $visit->fresh()->status);
        $this->assertNotNull($record->fresh());
        Storage::disk('private')->assertExists($record->file_path);
        $this->as($account)->getJson('/api/clinic/patient/auth/me')->assertOk();
    }

    #[Test]
    public function the_same_phone_starts_again_and_old_file_waits_for_reception(): void
    {
        $account = $this->account();
        $patient = $this->patient('سارة', $account, '249912345678');
        $this->appVisit($patient, $account, '2026-12-27', VisitStatus::COMPLETED);
        $this->as($account)->deleteJson(self::URL)->assertOk();

        $token = str_repeat('t', 64);
        Cache::put('clinic:patient_registration:' . hash('sha256', $token), '249912345678', 900);
        $this->guest()->postJson('/api/clinic/patient/auth/complete-profile', [
            'registration_token' => $token, 'full_name' => 'سارة محمد', 'gender' => 'male',
        ])->assertCreated();

        $this->assertNull($patient->fresh()->patient_account_id);
        $this->assertSame([$patient->id], PatientLinkRequest::where('status', PatientLinkRequest::PENDING)->pluck('patient_id')->all());
    }

    #[Test]
    public function suspended_accounts_guests_and_staff_cannot_use_it(): void
    {
        $account = $this->account();
        $account->update(['status' => 'suspended']);

        $this->as($account)->deleteJson(self::URL)->assertForbidden();
        $this->guest()->deleteJson(self::URL)->assertUnauthorized();
        $this->as($this->receptionist)->deleteJson(self::URL)->assertUnauthorized();

        $this->assertNotNull($account->fresh());
    }

    private function appVisit(Patient $patient, PatientAccount $account, string $date, VisitStatus $status = VisitStatus::BOOKED): Visit
    {
        $visit = app(ClinicVisitService::class)->bookVisit([
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id,
            'patient_id' => $patient->id, 'visit_date' => $date < self::TODAY ? '2027-01-31' : $date,
        ], $account);
        $visit->update(['status' => $status, 'visit_date' => $date]);

        return $visit;
    }

    private function record(Patient $patient, ?PatientAccount $uploader, string $status): MedicalRecord
    {
        static $number = 0;
        $path = "clinic/patients/{$patient->id}/" . (++$number) . '.pdf';
        Storage::disk('private')->put($path, 'x');

        return MedicalRecord::create([
            'patient_id' => $patient->id, 'category' => 'lab', 'record_date' => self::TODAY, 'file_path' => $path, 'disk' => 'private',
            'uploader_role' => $uploader ? 'patient' : 'lab', 'uploaded_by_account_id' => $uploader?->id, 'verification_status' => $status,
        ]);
    }
}
