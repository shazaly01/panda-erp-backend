<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use App\Modules\Clinic\Database\Seeders\ClinicDemoSeeder;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ClinicDemoSeederTest extends ClinicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    public function test_the_patient_app_shows_every_case(): void
    {
        $this->seed(ClinicDemoSeeder::class);
        $this->as($this->demoAccount());

        // التخصص الموجود قبلنا استُخدم ولم يتكرر
        $this->assertSame(1, Specialty::where('name', 'باطنية')->count());

        $visits = collect($this->getJson('/api/clinic/patient/visits')->assertOk()->json('data'));
        $today = $visits->firstWhere('visit_date', self::TODAY);
        $this->assertSame('waiting', $today['status']);
        $this->getJson("/api/clinic/patient/visits/{$today['id']}/live")->assertOk()
            ->assertJsonPath('data.ahead_count', 3)
            ->assertJsonPath('data.queue_number', $today['queue_number']);

        $this->assertTrue($visits->contains(fn (array $visit): bool => $visit['visit_date'] > self::TODAY && $visit['status'] === 'booked'));
        $this->assertTrue($visits->contains('status', 'cancelled'));
        $this->assertTrue($visits->contains(fn (array $visit): bool => $visit['follow_up_date'] > self::TODAY && $visit['status'] === 'completed'));
        $this->assertSame(3, MedicalRecord::count());

        $full = Doctor::whereRelation('user', 'username', 'demo_doctor_10')->firstOrFail();
        $slots = collect(app(\App\Modules\Clinic\Services\DoctorAvailabilityService::class)->slotsFor(collect([$full])->pipe(fn () => Doctor::whereKey($full->id)->get()))->get($full->id));
        $this->assertNotEmpty($slots);
        $this->assertSame(['full'], $slots->pluck('status')->unique()->values()->all());
    }

    public function test_running_again_repeats_nothing_and_keeps_manual_edits(): void
    {
        $own = $this->patient('مريض المختبِر');
        $ownVisit = $this->staffBook($own)->assertCreated()->json('data.id');
        $before = [$this->center->fresh()->toArray(), $this->doctor->fresh()->toArray()];

        $this->seed(ClinicDemoSeeder::class);
        $counts = $this->counts();
        $doctor = Doctor::whereRelation('user', 'username', 'demo_doctor_2')->firstOrFail();
        $doctor->update(['avatar_path' => 'clinic/doctor-photos/mine.webp', 'bio' => 'نبذة معدّلة']);
        $password = User::where('username', ClinicDemoSeeder::RECEPTION_USERNAME)->value('password');

        $this->seed(ClinicDemoSeeder::class);

        $this->assertSame($counts, $this->counts());
        $this->assertSame('clinic/doctor-photos/mine.webp', $doctor->fresh()->avatar_path);
        $this->assertSame('نبذة معدّلة', $doctor->fresh()->bio);
        $this->assertSame($password, User::where('username', ClinicDemoSeeder::RECEPTION_USERNAME)->value('password'));
        $this->assertSame($before, [$this->center->fresh()->toArray(), $this->doctor->fresh()->toArray()]);
        $this->assertSame(VisitStatus::WAITING, Visit::findOrFail($ownVisit)->status);
    }

    public function test_running_days_later_renews_the_queue_and_the_dates(): void
    {
        $this->seed(ClinicDemoSeeder::class);
        Carbon::setTestNow(Carbon::parse(self::TODAY)->addDays(9)->setTime(20, 30));
        $this->seed(ClinicDemoSeeder::class);

        $visits = Visit::whereIn('patient_id', $this->demoAccount()->patients()->select('id'))->get();
        $this->assertSame(1, $visits->where('status', VisitStatus::WAITING)->count());
        $this->assertTrue($visits->firstWhere('status', VisitStatus::WAITING)->visit_date->isToday());
        $this->assertTrue($visits->firstWhere('status', VisitStatus::BOOKED)->visit_date->isFuture());
        $this->assertTrue($visits->firstWhere('follow_up_date', '!=', null)->follow_up_date->isFuture());
    }

    public function test_it_refuses_a_production_server(): void
    {
        $this->app['env'] = 'production';

        try {
            // مباشرة دون db:seed: الأمر نفسه يسأل قبل العمل على production
            app(ClinicDemoSeeder::class)->run();
            $this->fail('عمل على سيرفر الإنتاج');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV=production', $exception->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, MedicalCenter::where('code', 'like', 'DEMO-%')->count());
    }

    private function demoAccount(): PatientAccount
    {
        return PatientAccount::where('phone', PhoneNumber::normalize(ClinicDemoSeeder::PATIENT_PHONE))->firstOrFail();
    }

    /** @return array<int, int> */
    private function counts(): array
    {
        return [
            User::count(), MedicalCenter::count(), Specialty::count(), Doctor::count(), DoctorSchedule::count(),
            Patient::count(), PatientAccount::count(), Visit::count(), MedicalRecord::count(),
        ];
    }
}
