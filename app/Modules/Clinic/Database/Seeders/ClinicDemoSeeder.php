<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use App\Models\User;
use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\Gender;
use App\Modules\Clinic\Enums\MedicalRecordCategory;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Services\ClinicVisitService;
use App\Modules\Clinic\Services\DoctorAvailabilityService;
use App\Modules\Clinic\Services\MedicalRecordService;
use App\Modules\Clinic\Support\PhoneNumber;
use App\Modules\Core\Services\SequenceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * بيانات وهمية كاملة لتجربة تطبيق المرضى. ليست ضمن أي seeder آخر، وتُشغّل بالاسم على سيرفر التجربة فقط.
 * تضيف ولا تعدّل بيانات غيرها. إعادة التشغيل لا تكرر شيئاً، بل تعيد دور اليوم من بدايته وتجدد المواعيد التي مضت.
 */
class ClinicDemoSeeder extends Seeder
{
    /** يميز مرضى التجربة عن غيرهم، ويراه الطاقم وحده. */
    public const MARK = 'بيانات تجريبية: ClinicDemoSeeder';
    public const PATIENT_PHONE = '0900000100';
    public const RECEPTION_USERNAME = 'demo_reception';

    private const LIVE_DOCTOR = 'demo_doctor_1';
    private const FULL_DOCTOR = 'demo_doctor_10';
    private const FOLLOW_UP_DAYS = 5;

    private const MORNING = ['صباحية', '09:00', '13:00'];
    private const EVENING = ['مسائية', '17:00', '21:00'];
    private const ALL_DAY = ['طوال اليوم', '00:00', '23:59'];

    private const CENTERS = [
        ['DEMO-C1', 'مركز النخيل الطبي', '0900000001', 'الخرطوم', 'شارع النيل'],
        ['DEMO-C2', 'عيادات الضفاف', '0900000002', 'أم درمان', 'شارع الأربعين'],
    ];

    private const SPECIALTIES = ['باطنية', 'أطفال', 'نساء وتوليد', 'عظام', 'جلدية', 'أسنان'];

    // الاسم، التخصص، المسمى، النبذة، الدقائق، [المركز، الغرفة، الأيام (0 = الأحد)، الفترات، السعة]
    private const DOCTORS = [
        ['د. طارق سعيد', 'باطنية', 'طبيب عام', 'كشف عام طوال اليوم.', 10, [[0, '2', [0, 1, 2, 3, 4, 5, 6], [self::ALL_DAY], null]]],
        ['د. هدى الأمين', 'باطنية', 'استشارية باطنية', 'متابعة الضغط والسكري وأمراض الجهاز الهضمي.', 10, [[0, '3', [0, 1, 2, 3, 4], [self::MORNING, self::EVENING], 20], [1, '7', [6], [self::MORNING], 15]]],
        ['د. مازن طه', 'أطفال', 'اختصاصي أطفال', 'متابعة النمو والتطعيمات وأمراض الأطفال.', 10, [[0, '1', [0, 2, 4, 6], [self::EVENING], 18]]],
        ['د. ريم عوض', 'نساء وتوليد', 'استشارية نساء وتوليد', 'متابعة الحمل والولادة.', 15, [[1, '2', [1, 3, 6], [self::MORNING, self::EVENING], 12]]],
        ['د. سامي بشير', 'عظام', 'اختصاصي جراحة عظام', 'الكسور وآلام المفاصل والظهر.', 15, [[0, '5', [1, 3], [self::EVENING], 12], [1, '4', [0, 4], [self::MORNING], 12]]],
        ['د. لبنى حسن', 'جلدية', 'اختصاصية جلدية', 'الأمراض الجلدية والحساسية.', 10, [[1, '6', [0, 1, 2, 3, 4], [self::EVENING], 16]]],
        ['د. عمر النور', 'أسنان', 'طبيب أسنان', 'الحشوات والتنظيف وعلاج الجذور.', 20, [[0, '8', [0, 1, 2, 3, 4, 6], [self::MORNING, self::EVENING], 10]]],
        ['د. سلمى إدريس', 'أطفال', 'استشارية أطفال وحديثي الولادة', 'رعاية المواليد والرضاعة والتطعيم.', 15, [[1, '1', [0, 1, 3], [self::MORNING], 14]]],
        ['د. إيمان الطيب', 'نساء وتوليد', 'اختصاصية نساء وتوليد', 'متابعة الحمل وتنظيم الأسرة.', 15, [[0, '4', [0, 2, 4], [self::EVENING], 14]]],
        ['د. ياسر عثمان', 'عظام', 'استشاري عظام ومفاصل', 'تبديل المفاصل وإصابات الملاعب.', 20, [[0, '6', [2], [self::EVENING], 2]]],
    ];

    private const CROWD = [
        ['محمد عبد الله الطاهر', Gender::MALE, 52], ['آمنة يوسف أحمد', Gender::FEMALE, 29], ['عثمان حسن بابكر', Gender::MALE, 41],
        ['زينب إبراهيم موسى', Gender::FEMALE, 63], ['خالد عمر الفاضل', Gender::MALE, 35], ['مريم صالح عيسى', Gender::FEMALE, 24],
        ['بدر الدين علي نور', Gender::MALE, 47], ['هاجر محمد الأمين', Gender::FEMALE, 38], ['الطيب آدم سليمان', Gender::MALE, 58],
    ];

    private User $receptionist;
    private ?string $newPassword = null;

    public function __construct(
        private readonly ClinicVisitService $visits,
        private readonly DoctorAvailabilityService $availability,
        private readonly MedicalRecordService $records,
        private readonly SequenceService $sequences
    ) {}

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('مرفوض: هذه بيانات وهمية، والسيرفر مضبوط على APP_ENV=production.');
        }

        // الأدوار والترقيم لمن لم يجهّز وحدة العيادات بعد. الموجود لا يُلمس حتى لا تضيع صلاحيات معدّلة.
        $hasRoles = Role::where('guard_name', 'api')->whereIn('name', ['Doctor', 'Receptionist'])->count() === 2;
        $hasSequences = DB::table('sequences')->whereIn('model', ['clinic_patient_file', 'clinic_visit_code'])->count() >= 2;
        if (! $hasRoles || ! $hasSequences) {
            $this->call(ClinicDatabaseSeeder::class);
        }

        [$account, $family, $doctors] = DB::transaction(function (): array {
            $centers = $this->centers();
            $doctors = $this->doctors($centers, $this->specialties());
            $this->receptionist = $this->receptionist($centers);
            $account = $this->account();
            $family = $this->family($account);
            $crowd = $this->crowd();

            $this->clearStaleVisits($doctors[self::LIVE_DOCTOR]);
            $this->history($account, $family, $doctors);
            $this->liveQueue($account, $family['mother'], $doctors[self::LIVE_DOCTOR], $crowd);
            $this->upcomingVisit($account, $family['son'], $doctors['demo_doctor_3']);
            $this->fillDoctor($doctors[self::FULL_DOCTOR], $crowd);

            return [$account, $family, $doctors];
        });

        // خارج المعاملة: الملف المحفوظ على القرص لا يرجع إذا تراجعت قاعدة البيانات
        $this->medicalRecords($account, $family, $doctors);
        $this->report();
    }

    /** @return array<int, MedicalCenter> */
    private function centers(): array
    {
        return array_map(function (array $row): MedicalCenter {
            [$code, $name, $phone, $city, $address] = $row;
            $center = MedicalCenter::withTrashed()->firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'type' => 'clinic', 'phone' => $phone, 'city' => $city, 'address' => $address]
            );
            $this->restore($center);

            return $center;
        }, self::CENTERS);
    }

    /** @return array<string, Specialty> التخصص الموجود يُستخدم كما هو حتى لا يظهر مرتين في التطبيق */
    private function specialties(): array
    {
        $key = fn (string $name): string => (string) preg_replace('/(^|\s)(و?)ال/u', '$1$2', trim($name));
        $existing = Specialty::withTrashed()->get()->sortBy(fn (Specialty $specialty): bool => $specialty->trashed());
        $specialties = [];

        foreach (self::SPECIALTIES as $index => $name) {
            $specialty = $existing->first(fn (Specialty $item): bool => $key($item->name) === $key($name))
                ?? Specialty::create(['code' => 'DEMO-S' . ($index + 1), 'name' => $name, 'sort_order' => $index]);
            $this->restore($specialty);
            $specialties[$name] = $specialty;
        }

        return $specialties;
    }

    /**
     * @param  array<int, MedicalCenter>  $centers
     * @param  array<string, Specialty>  $specialties
     * @return array<string, Doctor>
     */
    private function doctors(array $centers, array $specialties): array
    {
        $doctors = [];

        foreach (self::DOCTORS as $index => [$name, $specialty, $title, $bio, $minutes, $places]) {
            $username = 'demo_doctor_' . ($index + 1);
            $user = $this->user($username, $name, '09000003' . sprintf('%02d', $index + 1), 'Doctor');
            $doctor = Doctor::withTrashed()->firstOrCreate(['user_id' => $user->id], [
                'specialty_id' => $specialties[$specialty]->id, 'title' => $title, 'bio' => $bio, 'default_consultation_minutes' => $minutes,
            ]);
            $this->restore($doctor);
            $doctors[$username] = $doctor;

            // الطبيب الموجود يبقى بدوامه وصورته كما عدّلها المختبِر من اللوحة
            if (! $doctor->wasRecentlyCreated) {
                continue;
            }

            foreach ($places as [$center, $room, $days, $periods, $capacity]) {
                $doctor->medicalCenters()->attach($centers[$center]->id, ['room_number' => $room, 'is_active' => true]);

                foreach ($days as $day) {
                    foreach ($periods as [$label, $start, $end]) {
                        DoctorSchedule::create([
                            'medical_center_id' => $centers[$center]->id, 'doctor_id' => $doctor->id, 'day_of_week' => $day,
                            'shift_label' => $label, 'start_time' => $start, 'end_time' => $end, 'max_bookings' => $capacity,
                        ]);
                    }
                }
            }
        }

        return $doctors;
    }

    /** @param  array<int, MedicalCenter>  $centers */
    private function receptionist(array $centers): User
    {
        $password = Str::password(12, symbols: false);
        $user = $this->user(self::RECEPTION_USERNAME, 'استقبال التجربة', '0900000099', 'Receptionist', $password);
        $this->newPassword = $user->wasRecentlyCreated ? $password : null;

        foreach ($centers as $center) {
            DB::table('clinic_center_staff')->insertOrIgnore([
                'medical_center_id' => $center->id, 'user_id' => $user->id, 'staff_role' => 'reception',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $user;
    }

    /** السيرفر مفتوح على الإنترنت: كلمة المرور عشوائية دائماً. */
    private function user(string $username, string $name, string $phone, string $role, ?string $password = null): User
    {
        $user = User::withTrashed()->firstOrCreate(['username' => $username], [
            'full_name' => $name, 'phone' => $phone, 'status' => 'active', 'password' => $password ?? Str::random(40),
        ]);
        $this->restore($user);

        if (! $user->hasRole($role)) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function account(): PatientAccount
    {
        $account = PatientAccount::withTrashed()->firstOrCreate(['phone' => PhoneNumber::normalize(self::PATIENT_PHONE)], [
            'full_name' => 'سارة عبد الرحمن', 'password' => Str::random(64), 'phone_verified_at' => now(), 'status' => 'active',
        ]);
        $this->restore($account);

        return $account;
    }

    /** @return array<string, Patient> */
    private function family(PatientAccount $account): array
    {
        $members = [
            'mother'      => ['سارة عبد الرحمن', Gender::FEMALE, 33, PatientRelationType::SELF, 'O+', null],
            'son'         => ['يوسف أحمد', Gender::MALE, 7, PatientRelationType::CHILD, 'A+', null],
            'daughter'    => ['ليان أحمد', Gender::FEMALE, 3, PatientRelationType::CHILD, 'O+', null],
            'grandmother' => ['فاطمة إدريس', Gender::FEMALE, 64, PatientRelationType::MOTHER, 'B+', 'ضغط الدم، السكري'],
        ];

        return array_map(fn (array $row): Patient => $this->patient(
            ['patient_account_id' => $account->id, 'full_name' => $row[0]],
            ['gender' => $row[1], 'birth_date' => $this->birthDate($row[2]), 'relation_type' => $row[3], 'blood_type' => $row[4], 'chronic_diseases' => $row[5], 'phone' => $account->phone]
        ), $members);
    }

    /** @return Collection<int, Patient> مرضى آخرون يملؤون الدور والمواعيد */
    private function crowd(): Collection
    {
        return collect(self::CROWD)->map(fn (array $row, int $index): Patient => $this->patient(
            ['phone' => '09000002' . sprintf('%02d', $index + 1), 'notes' => self::MARK],
            ['full_name' => $row[0], 'gender' => $row[1], 'birth_date' => $this->birthDate($row[2]), 'relation_type' => PatientRelationType::SELF]
        ));
    }

    private function patient(array $identity, array $details): Patient
    {
        return Patient::where($identity)->first() ?? Patient::create([
            ...$identity, ...$details, 'notes' => self::MARK, 'file_number' => $this->sequences->generateNumber('clinic_patient_file'),
        ]);
    }

    private function birthDate(int $age): string
    {
        return today()->subYears($age)->subMonths(4)->toDateString();
    }

    /** دور اليوم عند طبيب الدور الحي يبدأ من جديد، وما مضى يومه دون أن يكتمل يُزال. الزيارات المكتملة تبقى. */
    private function clearStaleVisits(Doctor $liveDoctor): void
    {
        $finished = [VisitStatus::COMPLETED->value, VisitStatus::CANCELLED->value];

        Visit::whereIn('patient_id', Patient::where('notes', self::MARK)->select('id'))
            ->where(fn ($query) => $query
                ->where(fn ($today) => $today->where('doctor_id', $liveDoctor->id)->whereDate('visit_date', today()))
                ->orWhere(fn ($past) => $past->whereDate('visit_date', '<', today())->whereNotIn('status', $finished)))
            ->get()
            ->each(fn (Visit $visit) => $visit->forceDelete());

        ClinicShift::where('doctor_id', $liveDoctor->id)->whereDate('shift_date', '<', today())->open()
            ->update(['status' => ShiftStatus::CLOSED->value, 'actual_end_time' => now()]);
    }

    /** @param array<string, Patient> $family @param array<string, Doctor> $doctors */
    private function history(PatientAccount $account, array $family, array $doctors): void
    {
        $this->pastVisit($account, $family['mother'], $doctors['demo_doctor_4'], 62, 'متابعة دورية', 'فحص سليم، ويُنصح بالحديد وحمض الفوليك.');
        $this->pastVisit($account, $family['son'], $doctors['demo_doctor_3'], 41, 'سعال وحرارة منذ يومين', 'التهاب في الحلق.');
        $this->pastVisit($account, $family['daughter'], $doctors['demo_doctor_8'], 20, 'جرعة تطعيم', 'تم التطعيم، والنمو مناسب للعمر.');
        $this->pastVisit($account, $family['mother'], $doctors['demo_doctor_6'], 12, 'حساسية في الجلد', null, VisitStatus::CANCELLED);

        $checkup = $this->pastVisit($account, $family['grandmother'], $doctors['demo_doctor_2'], 25, 'متابعة الضغط والسكري', 'الضغط مستقر، مع تعديل جرعة السكري.');
        // المراجعة قادمة دائماً حتى تظهر بطاقتها في الرئيسية
        if ($checkup->follow_up_date === null || $checkup->follow_up_date->isPast()) {
            $checkup->update(['follow_up_date' => today()->addDays(self::FOLLOW_UP_DAYS)]);
        }
    }

    private function pastVisit(
        PatientAccount $account,
        Patient $patient,
        Doctor $doctor,
        int $daysAgo,
        string $complaint,
        ?string $diagnosis,
        VisitStatus $status = VisitStatus::COMPLETED
    ): Visit {
        $existing = Visit::where(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'chief_complaint' => $complaint])->first();
        if ($existing) {
            return $existing;
        }

        // أقرب يوم دوام للطبيب قبل التاريخ المطلوب. من حُذف دوامه من اللوحة تُسجل زيارته في اليوم نفسه
        $schedules = $doctor->schedules()->orderBy('start_time')->get();
        $date = CarbonImmutable::today()->subDays($daysAgo);
        for ($step = 0; $step < 7 && $schedules->isNotEmpty() && ! $schedules->contains('day_of_week', $date->dayOfWeek); $step++) {
            $date = $date->subDay();
        }
        $schedule = $schedules->firstWhere('day_of_week', $date->dayOfWeek);
        $centerId = $schedule?->medical_center_id ?? $doctor->medicalCenters()->firstOrFail()->id;
        $start = $date->setTimeFromTimeString($schedule?->start_time ?? '09:00');

        $shift = ClinicShift::create([
            'medical_center_id' => $centerId, 'doctor_id' => $doctor->id, 'schedule_id' => $schedule?->id,
            'shift_date' => $date->toDateString(), 'shift_label' => $schedule?->shift_label,
            'scheduled_start_time' => $schedule?->start_time, 'scheduled_end_time' => $schedule?->end_time,
            'status' => ShiftStatus::CLOSED, 'actual_start_time' => $start, 'actual_end_time' => $start->addHours(3),
        ]);
        $attended = $status === VisitStatus::COMPLETED;

        return Visit::create([
            'visit_code' => $this->sequences->generateNumber('clinic_visit_code'),
            'medical_center_id' => $centerId, 'clinic_shift_id' => $shift->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
            'booked_by_account_id' => $account->id, 'visit_date' => $date->toDateString(), 'booking_source' => BookingSource::APP,
            'queue_number' => 'A-001', 'sort_order' => 100, 'status' => $status, 'is_confirmed_by_patient' => $attended,
            'check_in_at' => $attended ? $start : null,
            'entered_at' => $attended ? $start->addMinutes(20) : null,
            'exited_at' => $attended ? $start->addMinutes(32) : null,
            'chief_complaint' => $complaint, 'diagnosis' => $diagnosis, 'cancelled_reason' => $attended ? null : 'ظرف طارئ',
        ]);
    }

    /**
     * انتهى ثلاثة، والرابع عند الطبيب، وأمام سارة ثلاثة، وبعدها اثنان.
     *
     * @param  Collection<int, Patient>  $crowd
     */
    private function liveQueue(PatientAccount $account, Patient $mother, Doctor $doctor, Collection $crowd): void
    {
        // حذف المختبِر دوامه من اللوحة أو غيّر يومه: لا دور اليوم
        $schedule = $doctor->schedules()->active()->forDay(today()->dayOfWeek)->orderByDesc('end_time')->first();
        if (! $schedule || $schedule->hasEndedOn(today()->toDateString())) {
            $this->command?->warn('لا دوام اليوم للطبيب ' . $doctor->user->full_name . '، فلم يُنشأ الدور الحي.');

            return;
        }

        ClinicShift::forSchedule($schedule)->forDate(today()->toDateString())->get()->each(fn (ClinicShift $shift) => $shift->update([
            'status' => ShiftStatus::ACTIVE, 'actual_end_time' => null, 'closed_by_user_id' => null,
        ]));

        $book = fn (Patient $patient, User|PatientAccount $actor): Visit => $this->visits->bookVisit([
            'medical_center_id' => $schedule->medical_center_id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
            'visit_date' => today()->toDateString(), 'schedule_id' => $schedule->id, 'booking_source' => BookingSource::WALK_IN->value,
        ], $actor);

        foreach ($crowd->take(3)->values() as $index => $patient) {
            $entered = now()->subMinutes(44 - $index * 12);
            $book($patient, $this->receptionist)->update([
                'status' => VisitStatus::COMPLETED, 'check_in_at' => $entered->copy()->subMinutes(20),
                'entered_at' => $entered, 'exited_at' => $entered->copy()->addMinutes(11), 'diagnosis' => 'نزلة برد.',
            ]);
        }

        $inRoom = $book($crowd[3], $this->receptionist);
        $this->visits->callNext($inRoom);
        $inRoom->update(['check_in_at' => now()->subMinutes(30), 'entered_at' => now()->subMinutes(6)]);

        $crowd->slice(4, 3)->each(fn (Patient $patient) => $book($patient, $this->receptionist));
        $this->visits->checkIn($book($mother, $account));
        $crowd->slice(7, 2)->each(fn (Patient $patient) => $book($patient, $this->receptionist));
    }

    private function upcomingVisit(PatientAccount $account, Patient $patient, Doctor $doctor): void
    {
        $hasUpcoming = Visit::where(['patient_id' => $patient->id, 'doctor_id' => $doctor->id])
            ->whereDate('visit_date', '>=', today())
            ->whereIn('status', [VisitStatus::BOOKED->value, VisitStatus::CONFIRMED->value])
            ->exists();
        $slot = $hasUpcoming ? null : $this->openSlots($doctor)->first(fn (array $slot): bool => $slot['date'] > today()->toDateString());

        if ($slot) {
            $this->visits->bookVisit($this->booking($doctor, $patient, $slot), $account);
        }
    }

    /**
     * طبيب لا يوجد عنده مكان، ليظهر كيف يتصرف التطبيق معه.
     *
     * @param  Collection<int, Patient>  $crowd
     */
    private function fillDoctor(Doctor $doctor, Collection $crowd): void
    {
        foreach ($this->openSlots($doctor) as $slot) {
            // دوام عدّله المختبِر إلى سعة كبيرة أو مفتوحة لا نملؤه
            if ($slot['remaining'] === null || $slot['remaining'] > $crowd->count()) {
                continue;
            }

            $booked = Visit::where('doctor_id', $doctor->id)->whereDate('visit_date', $slot['date'])->pluck('patient_id');
            $crowd->whereNotIn('id', $booked)->take($slot['remaining'])
                ->each(fn (Patient $patient) => $this->visits->bookVisit($this->booking($doctor, $patient, $slot), $this->receptionist));
        }
    }

    private function openSlots(Doctor $doctor): Collection
    {
        return $this->availability->slotsFor(Doctor::whereKey($doctor->id)->active()->get())->get($doctor->id, collect())
            ->where('status', 'available')->values();
    }

    private function booking(Doctor $doctor, Patient $patient, array $slot): array
    {
        return [
            'medical_center_id' => $slot['medical_center_id'], 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
            'visit_date' => $slot['date'], 'schedule_id' => $slot['schedule_id'],
            'booking_source' => BookingSource::RECEPTION->value,
        ];
    }

    /** @param array<string, Patient> $family @param array<string, Doctor> $doctors */
    private function medicalRecords(PatientAccount $account, array $family, array $doctors): void
    {
        $rows = [
            [$family['grandmother'], $doctors['demo_doctor_2'], MedicalRecordCategory::LAB, 'صورة دم كاملة', 'lab.png', 'image/png', 25, $this->receptionist],
            [$family['mother'], $doctors['demo_doctor_4'], MedicalRecordCategory::REPORT, 'تقرير الفحص الدوري', 'report.pdf', 'application/pdf', 62, $this->receptionist],
            // رفعته المريضة من التطبيق وينتظر اعتماد العيادة
            [$family['son'], null, MedicalRecordCategory::LAB, 'تحليل من مختبر خارجي', 'lab.png', 'image/png', 3, $account],
        ];

        foreach ($rows as [$patient, $doctor, $category, $title, $file, $mime, $daysAgo, $actor]) {
            // المحذوف يُحسب أيضاً: من جرّب حذف مستند لا يعود إليه
            if (MedicalRecord::withTrashed()->where(['patient_id' => $patient->id, 'title' => $title])->exists()) {
                continue;
            }

            $visit = $doctor ? Visit::where(['patient_id' => $patient->id, 'doctor_id' => $doctor->id])->oldest('visit_date')->first() : null;
            $this->records->store([
                'patient_id' => $patient->id, 'visit_id' => $visit?->id, 'category' => $category->value, 'title' => $title,
                'record_date' => $visit?->visit_date->toDateString() ?? today()->subDays($daysAgo)->toDateString(),
            ], new UploadedFile(__DIR__ . '/demo/' . $file, $file, $mime, null, true), $actor);
        }
    }

    private function restore(MedicalCenter|Specialty|User|Doctor|PatientAccount $model): void
    {
        if ($model->trashed()) {
            $model->restore();
        }
    }

    private function report(): void
    {
        $this->command?->info('بيانات التجربة جاهزة.');
        $this->command?->line('الدخول إلى التطبيق برقم: ' . self::PATIENT_PHONE);
        $this->command?->line('الاستقبال في اللوحة: ' . self::RECEPTION_USERNAME . ($this->newPassword !== null
            ? ' وكلمة المرور: ' . $this->newPassword . ' (تظهر مرة واحدة، احفظها)'
            : ' (كلمة المرور كما هي)'));
    }
}

// على سيرفر التجربة فقط:
// php artisan db:seed --class="App\\Modules\\Clinic\\Database\\Seeders\\ClinicDemoSeeder"
