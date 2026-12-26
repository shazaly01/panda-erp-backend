<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientDevice;
use App\Modules\Clinic\Models\PatientNotification;
use App\Modules\Clinic\Models\Visit;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

class PatientNotificationTest extends ClinicTestCase
{
    private string $directory;
    private PatientAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/clinic-fcm-' . uniqid();
        mkdir($this->directory);
        file_put_contents($this->directory . '/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $this->directory . '/openssl.cnf']);
        openssl_pkey_export($key, $pem, null, ['config' => $this->directory . '/openssl.cnf']);
        file_put_contents($this->directory . '/firebase.json', json_encode([
            'project_id' => 'clinic-test', 'client_email' => 'push@clinic-test', 'private_key' => $pem,
        ]));
        config(['clinic.patient_app.notifications.firebase_credentials' => $this->directory . '/firebase.json', 'clinic.patient_app.notifications.clinic_code' => null]);

        $this->account = $this->account();
        PatientDevice::create(['patient_account_id' => $this->account->id, 'fcm_token' => 'device-1', 'platform' => 'android']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function patient_is_called_once_and_the_text_reveals_nothing(): void
    {
        $this->fakeFirebase();
        $visit = $this->visitFor('سارة أحمد');
        $this->openShift();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);

        $this->sendDue();
        $this->sendDue();

        $pushes = $this->pushes();
        $this->assertCount(1, $pushes);
        $this->assertSame(['type' => 'called', 'visit_id' => (string) $visit], $pushes[0]['data']);
        $this->assertSame('device-1', $pushes[0]['fid']);
        $this->assertArrayNotHasKey('token', $pushes[0], 'Google ترفض تحديد الهاتف بحقلين');
        $this->assertStringNotContainsString('سارة', json_encode($pushes[0], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('باطنية', json_encode($pushes[0], JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function push_names_the_clinic_so_the_app_opens_the_right_one(): void
    {
        config(['clinic.patient_app.notifications.clinic_code' => 'NAKHEEL']);
        $this->fakeFirebase();
        $visit = $this->visitFor();
        $this->openShift();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);

        $this->sendDue();

        $this->assertSame(['type' => 'called', 'visit_id' => (string) $visit, 'clinic_code' => 'NAKHEEL'], $this->pushes()[0]['data']);
    }

    #[Test]
    public function patient_returning_from_the_lab_is_called_again(): void
    {
        $this->fakeFirebase();
        $visit = $this->visitFor();
        $this->openShift();

        $this->staff("visits/{$visit}/call-next", $this->doctorUser);
        $this->sendDue();
        $this->staff("visits/{$visit}/send-to-lab", $this->doctorUser);
        Carbon::setTestNow(now()->addMinutes(40));
        $this->staff("visits/{$visit}/ready-for-review", $this->receptionist);
        $this->sendDue();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);
        $this->sendDue();

        $this->assertSame(['called', 'review_ready', 'called'], $this->pushedTypes());
    }

    #[Test]
    public function near_turn_waits_until_the_queue_really_gets_close(): void
    {
        $this->fakeFirebase();
        $others = [];
        for ($i = 0; $i < 4; $i++) {
            $others[] = $this->staffBook($this->patient("آخر {$i}"), ['booking_source' => 'app'])->assertCreated()->json('data.id');
        }
        $visit = $this->visitFor(source: 'app');
        $this->assertSame('booked', Visit::find($visit)->status->value);
        $this->openShift();

        $this->sendDue();
        $this->assertSame([], $this->pushedTypes(), 'لم يحضر أحد بعد لكن أمامه أربعة حاجزين');

        foreach ([0, 1] as $index) {
            $this->staff("visits/{$others[$index]}/check-in", $this->receptionist);
            $this->staff("visits/{$others[$index]}/call-next", $this->doctorUser);
            $this->staff("visits/{$others[$index]}/complete", $this->doctorUser, ['diagnosis' => 'سليم']);
        }
        $this->sendDue();
        $this->sendDue();

        $this->assertSame(['near_turn'], $this->pushedTypes());
    }

    #[Test]
    public function late_patient_is_told_to_return_to_reception(): void
    {
        $this->fakeFirebase();
        $visit = $this->visitFor();
        $this->openShift();
        $this->staff("visits/{$visit}/skip-late", $this->receptionist);

        $this->sendDue();

        $this->assertSame(['late'], $this->pushedTypes());
    }

    #[Test]
    public function reminder_is_sent_the_evening_before_only(): void
    {
        $this->fakeFirebase();
        $visit = $this->visitFor(source: 'app');
        Visit::whereKey($visit)->update(['visit_date' => '2027-01-04']);

        $this->sendDue();
        $this->assertSame([], $this->pushedTypes());

        Carbon::setTestNow(self::TODAY . ' 18:05:00');
        $this->sendDue();
        $this->sendDue();
        $this->assertSame(['reminder'], $this->pushedTypes());
    }

    #[Test]
    public function only_documents_added_by_staff_are_announced(): void
    {
        $this->fakeFirebase();
        $patient = $this->patient('سارة', $this->account);
        foreach (['lab' => 'approved', 'patient' => 'approved', 'reception' => 'pending'] as $role => $status) {
            MedicalRecord::create([
                'patient_id' => $patient->id, 'category' => 'lab', 'title' => 'فحص سكري', 'record_date' => self::TODAY, 'file_path' => "x/{$role}.pdf",
                'uploader_role' => $role, 'verification_status' => $status,
            ]);
        }
        // كرت الزيارة لا يراه المريض، فلا يُعلَن عنه
        MedicalRecord::create([
            'patient_id' => $patient->id, 'category' => 'visit_card', 'title' => 'كرت الزيارة', 'record_date' => self::TODAY, 'file_path' => 'x/card.jpg',
            'uploader_role' => 'reception', 'verification_status' => 'approved',
        ]);

        $this->sendDue();

        $this->assertSame(['new_document'], $this->pushedTypes());
        $this->assertStringNotContainsString('سكري', json_encode($this->pushes(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function failed_push_is_retried_three_times_at_most(): void
    {
        $this->fakeFirebase(Http::response(['error' => ['status' => 'NOT_FOUND']], 404));
        $visit = $this->visitFor();
        $this->openShift();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);

        for ($i = 0; $i < 5; $i++) {
            $this->sendDue();
        }

        $this->assertCount(3, $this->pushes());
        $this->assertSame('pending', PatientNotification::sole()->status);
        $this->assertSame(1, PatientDevice::count(), 'خطأ إعداد المشروع لا يحذف الأجهزة');
    }

    #[Test]
    public function device_without_the_app_is_removed(): void
    {
        $this->fakeFirebase(Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404));
        $visit = $this->visitFor();
        $this->openShift();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);

        $this->sendDue();

        $this->assertSame(0, PatientDevice::count());
    }

    #[Test]
    public function nothing_happens_when_disabled_or_without_credentials(): void
    {
        $this->fakeFirebase();
        $visit = $this->visitFor();
        $this->openShift();
        $this->staff("visits/{$visit}/call-next", $this->doctorUser);

        config(['clinic.patient_app.enabled' => false]);
        $this->sendDue();
        config(['clinic.patient_app.enabled' => true, 'clinic.patient_app.notifications.firebase_credentials' => null]);
        $this->sendDue();

        Http::assertNothingSent();
        $this->assertSame(0, PatientNotification::count());
    }

    #[Test]
    public function device_follows_the_last_account_and_is_removed_on_logout(): void
    {
        $other = $this->account('249911111111');
        $token = $other->createToken('phone')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/clinic/patient/devices', ['fcm_token' => 'device-1', 'platform' => 'android'])->assertOk();
        $this->assertSame($other->id, PatientDevice::sole()->patient_account_id);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/clinic/patient/auth/logout')->assertOk();
        $this->assertSame(0, PatientDevice::count());

        $this->guest()->postJson('/api/clinic/patient/devices', ['fcm_token' => 'x', 'platform' => 'android'])->assertUnauthorized();
    }

    #[Test]
    public function moved_appointment_is_reminded_again_on_its_new_date(): void
    {
        $visit = $this->staffBook($this->patient('سارة', $this->account), ['visit_date' => '2027-01-10', 'schedule_id' => $this->morning->id])->assertCreated()->json('data.id');
        $this->fakeFirebase();
        Carbon::setTestNow('2027-01-09 18:05:00');
        $this->sendDue();

        $this->staff("visits/{$visit}/move", $this->receptionist, ['doctor_id' => $this->doctor->id, 'visit_date' => '2027-01-17', 'schedule_id' => $this->morning->id]);
        Carbon::setTestNow('2027-01-16 18:05:00');
        $this->sendDue();
        $this->sendDue();

        $this->assertSame(2, PatientNotification::where('type', 'reminder')->where('visit_id', $visit)->count());
    }

    private function visitFor(string $name = 'سارة', string $source = 'walk_in'): int
    {
        return $this->staffBook($this->patient($name, $this->account), ['booking_source' => $source])->assertCreated()->json('data.id');
    }

    private function openShift(): void
    {
        $this->staff('shifts/' . ClinicShift::sole()->id . '/open', $this->receptionist);
    }

    private function staff(string $path, $actor, array $data = []): void
    {
        $this->as($actor)->postJson("/api/clinic/{$path}", $data)->assertOk();
    }

    private function sendDue(): void
    {
        $this->artisan('clinic:send-patient-notifications')->assertSuccessful();
    }

    private function fakeFirebase(mixed $response = null): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']),
            'fcm.googleapis.com/v1/projects/clinic-test/*' => $response ?? Http::response(['name' => 'ok']),
        ]);
    }

    private function pushes(): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $pair): array => $pair[0]->data()['message'])->values()->all();
    }

    private function pushedTypes(): array
    {
        return array_column(array_column($this->pushes(), 'data'), 'type');
    }
}
