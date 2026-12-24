<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Database\Seeders\ClinicDatabaseSeeder;
use App\Modules\Clinic\Enums\Gender;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Specialty;
use Carbon\Carbon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * بيئة مشتركة لاختبارات العيادات: مركز واحد، طبيب بفترتين (صباحية ومسائية) يوم الأحد، وموظف استقبال.
 * الوقت مثبّت على الأحد 2027-01-03 الساعة 08:00، ويتم الدخول بتوكنات حقيقية لاختبار عزل المرضى عن الطاقم.
 */
abstract class ClinicTestCase extends TestCase
{
    use RefreshDatabase;

    protected const TODAY = '2027-01-03';

    protected MedicalCenter $center;
    protected Doctor $doctor;
    protected User $doctorUser;
    protected User $receptionist;
    protected DoctorSchedule $morning;
    protected DoctorSchedule $evening;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::TODAY . ' 08:00:00');
        config(['clinic.patient_app.enabled' => true]);

        $this->seed(ClinicDatabaseSeeder::class);

        $this->center = MedicalCenter::create(['code' => 'C-1', 'name' => 'مركز الاختبار', 'notes' => 'ملاحظة داخلية']);
        $specialty = Specialty::create(['code' => 'S-1', 'name' => 'باطنية']);

        $this->doctorUser = User::factory()->create(['full_name' => 'د. هدى']);
        $this->doctorUser->assignRole('Doctor');
        $this->doctor = Doctor::create(['user_id' => $this->doctorUser->id, 'specialty_id' => $specialty->id, 'default_consultation_minutes' => 10]);
        $this->doctor->medicalCenters()->attach($this->center->id, ['room_number' => '3', 'is_active' => true]);

        $this->morning = $this->schedule('صباحية', '09:00', '13:00');
        $this->evening = $this->schedule('مسائية', '17:00', '21:00');

        $this->receptionist = User::factory()->create();
        $this->receptionist->assignRole('Receptionist');
        DB::table('clinic_center_staff')->insert([
            'medical_center_id' => $this->center->id, 'user_id' => $this->receptionist->id,
            'staff_role' => 'reception', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function schedule(string $label, string $start, string $end, ?int $max = null): DoctorSchedule
    {
        return DoctorSchedule::create([
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id, 'day_of_week' => 0,
            'shift_label' => $label, 'start_time' => $start, 'end_time' => $end, 'max_bookings' => $max,
        ]);
    }

    protected function as(Authenticatable $actor): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($actor->createToken('test')->plainTextToken);
    }

    protected function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withoutToken();
    }

    protected function patient(string $name = 'مريض', ?PatientAccount $account = null, ?string $phone = null): Patient
    {
        static $number = 0;

        return Patient::create([
            'file_number' => 'T-' . (++$number), 'full_name' => $name, 'gender' => Gender::MALE, 'phone' => $phone,
            'patient_account_id' => $account?->id, 'relation_type' => PatientRelationType::SELF,
        ]);
    }

    protected function account(string $phone = '249912345678'): PatientAccount
    {
        return PatientAccount::create([
            'full_name' => 'سارة', 'phone' => $phone, 'password' => 'unused-secret', 'phone_verified_at' => now(), 'status' => 'active',
        ]);
    }

    /** حجز من الاستقبال */
    protected function staffBook(Patient $patient, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->receptionist)->postJson('/api/clinic/visits', array_merge([
            'medical_center_id' => $this->center->id, 'doctor_id' => $this->doctor->id,
            'patient_id' => $patient->id, 'visit_date' => self::TODAY,
        ], $extra));
    }
}
