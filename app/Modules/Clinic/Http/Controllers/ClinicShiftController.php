<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Http\Requests\ClinicShift\NextPatientRequest;
use App\Modules\Clinic\Http\Requests\ClinicShift\StoreClinicShiftRequest;
use App\Modules\Clinic\Http\Requests\ClinicShift\UpdateClinicShiftRequest;
use App\Modules\Clinic\Http\Resources\ClinicShiftResource;
use App\Modules\Clinic\Http\Resources\VisitResource;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Services\ClinicVisitService;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClinicShiftController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ClinicShift::class);

        $query = ClinicShift::query()
            ->with(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule'])
            ->withCount('visits')
            ->orderByDesc('shift_date')
            ->orderBy('scheduled_start_time')
            ->orderByDesc('id');

        ClinicCenterScope::applyCenterFilter($query, $request->user());

        if ($request->filled('medical_center_id')) {
            $query->where('medical_center_id', $request->integer('medical_center_id'));
        }

        if ($request->filled('doctor_id')) {
            $query->where('doctor_id', $request->integer('doctor_id'));
        }

        if ($request->filled('shift_date')) {
            $query->forDate((string) $request->input('shift_date'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('shift_date', '>=', (string) $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('shift_date', '<=', (string) $request->input('to_date'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->boolean('open_only')) {
            $query->open();
        }

        if ($request->boolean('all')) {
            return ClinicShiftResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return ClinicShiftResource::collection($query->paginate($perPage));
    }

    public function store(StoreClinicShiftRequest $request): JsonResponse
    {
        $this->authorize('create', ClinicShift::class);

        $data = $request->validated();
        $centerId = (int) $data['medical_center_id'];
        $doctorId = (int) $data['doctor_id'];

        $this->authorize('createInCenter', [ClinicShift::class, $centerId]);

        $isAssigned = DB::table('clinic_center_doctor')
            ->where('medical_center_id', $centerId)
            ->where('doctor_id', $doctorId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $isAssigned) {
            throw ValidationException::withMessages([
                'doctor_id' => ['الطبيب غير مرتبط بهذا المركز الصحي أو ارتباطه غير مفعّل.'],
            ]);
        }

        if (! empty($data['schedule_id'])) {
            $schedule = DoctorSchedule::whereKey((int) $data['schedule_id'])
                ->where('medical_center_id', $centerId)
                ->where('doctor_id', $doctorId)
                ->first();

            if (! $schedule) {
                throw ValidationException::withMessages([
                    'schedule_id' => ['جدول الدوام المحدد لا يتبع لهذا الطبيب في هذا المركز الصحي.'],
                ]);
            }

            $data['shift_label'] = $data['shift_label'] ?? $schedule->shift_label;
            $data['scheduled_start_time'] = $data['scheduled_start_time'] ?? $schedule->start_time;
            $data['scheduled_end_time'] = $data['scheduled_end_time'] ?? $schedule->end_time;
        }

        if (! empty($data['scheduled_start_time']) && ! empty($data['scheduled_end_time'])) {
            $startShort = substr((string) $data['scheduled_start_time'], 0, 5);
            $endShort = substr((string) $data['scheduled_end_time'], 0, 5);

            if ($endShort <= $startShort) {
                throw ValidationException::withMessages([
                    'scheduled_end_time' => ['وقت النهاية المجدول يجب أن يكون بعد وقت البداية.'],
                ]);
            }
        }

        $data['status'] = ShiftStatus::SCHEDULED;
        $data['opened_by_user_id'] = $request->user()?->id;

        $shift = DB::transaction(function () use ($data): ClinicShift {
            Doctor::whereKey((int) $data['doctor_id'])->lockForUpdate()->first();
            $this->ensureNoOpenShiftForSamePeriod($data);

            return ClinicShift::create($data);
        });
        $shift->load(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);

        return (new ClinicShiftResource($shift))
            ->additional(['message' => 'تم إنشاء وردية العيادة بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * حجوزات تطبيق المرضى تنشئ وردية الفترة مسبقاً، فوجود وردية ثانية يقسم المرضى بين طابورين.
     */
    private function ensureNoOpenShiftForSamePeriod(array $data): void
    {
        $scheduleId = $data['schedule_id'] ?? null;
        $start = $data['scheduled_start_time'] ?? null;
        $end = $data['scheduled_end_time'] ?? null;

        if ($scheduleId === null && ($start === null || $end === null)) {
            return;
        }

        $duplicateExists = ClinicShift::open()
            ->where('medical_center_id', (int) $data['medical_center_id'])
            ->where('doctor_id', (int) $data['doctor_id'])
            ->forDate((string) $data['shift_date'])
            ->where(function ($query) use ($scheduleId, $start, $end): void {
                if ($scheduleId !== null) {
                    $query->where('schedule_id', (int) $scheduleId);
                }

                if ($start !== null && $end !== null) {
                    $query->orWhere(fn ($overlap) => $overlap
                        ->where('scheduled_start_time', '<', $end)
                        ->where('scheduled_end_time', '>', $start));
                }
            })
            ->lockForUpdate()
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'schedule_id' => ['توجد وردية مفتوحة لهذا الطبيب في نفس الفترة، يرجى استخدامها بدل إنشاء وردية جديدة.'],
            ]);
        }
    }

    public function show(ClinicShift $clinicShift): ClinicShiftResource
    {
        $this->authorize('view', $clinicShift);

        $clinicShift->load([
            'medicalCenter',
            'doctor.user',
            'doctor.specialty',
            'schedule',
            'visits' => fn ($query) => $query->orderedQueue()->with('patient'),
        ]);

        return new ClinicShiftResource($clinicShift);
    }

    public function update(UpdateClinicShiftRequest $request, ClinicShift $clinicShift): ClinicShiftResource
    {
        $this->authorize('update', $clinicShift);

        $data = $request->validated();

        if (array_key_exists('schedule_id', $data) && $data['schedule_id'] !== null) {
            $schedule = DoctorSchedule::whereKey((int) $data['schedule_id'])
                ->where('medical_center_id', (int) $clinicShift->medical_center_id)
                ->where('doctor_id', (int) $clinicShift->doctor_id)
                ->first();

            if (! $schedule) {
                throw ValidationException::withMessages([
                    'schedule_id' => ['جدول الدوام المحدد لا يتبع لهذا الطبيب في هذا المركز الصحي.'],
                ]);
            }
        }

        $effectiveStart = array_key_exists('scheduled_start_time', $data)
            ? $data['scheduled_start_time']
            : $clinicShift->scheduled_start_time;
        $effectiveEnd = array_key_exists('scheduled_end_time', $data)
            ? $data['scheduled_end_time']
            : $clinicShift->scheduled_end_time;

        if ($effectiveStart !== null && $effectiveEnd !== null) {
            $startShort = substr((string) $effectiveStart, 0, 5);
            $endShort = substr((string) $effectiveEnd, 0, 5);

            if ($endShort <= $startShort) {
                throw ValidationException::withMessages([
                    'scheduled_end_time' => ['وقت النهاية المجدول يجب أن يكون بعد وقت البداية.'],
                ]);
            }
        }

        $clinicShift->update($data);

        return (new ClinicShiftResource($clinicShift->fresh(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule'])))
            ->additional(['message' => 'تم تحديث بيانات الوردية بنجاح.']);
    }

    public function open(Request $request, ClinicShift $clinicShift): ClinicShiftResource
    {
        $this->authorize('open', $clinicShift);

        $updatedShift = DB::transaction(function () use ($request, $clinicShift): ClinicShift {
            $locked = ClinicShift::whereKey($clinicShift->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ShiftStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إعادة فتح وردية مغلقة.'],
                ]);
            }

            $locked->update([
                'status'            => ShiftStatus::ACTIVE,
                'actual_start_time' => $locked->actual_start_time ?? now(),
                'opened_by_user_id' => $locked->opened_by_user_id ?? $request->user()?->id,
            ]);

            return $locked->fresh(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);
        });

        return (new ClinicShiftResource($updatedShift))
            ->additional(['message' => 'تم فتح وبدء وردية العيادة بنجاح.']);
    }

    public function pause(Request $request, ClinicShift $clinicShift): ClinicShiftResource
    {
        $this->authorize('pause', $clinicShift);

        $updatedShift = DB::transaction(function () use ($clinicShift): ClinicShift {
            $locked = ClinicShift::whereKey($clinicShift->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ShiftStatus::PAUSED) {
                return $locked->load(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);
            }

            if ($locked->status !== ShiftStatus::ACTIVE) {
                throw ValidationException::withMessages([
                    'status' => ['يمكن إيقاف الوردية مؤقتاً فقط عندما تكون نشطة.'],
                ]);
            }

            $locked->update([
                'status' => ShiftStatus::PAUSED,
            ]);

            return $locked->fresh(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);
        });

        return (new ClinicShiftResource($updatedShift))
            ->additional(['message' => 'تم إيقاف وردية العيادة مؤقتاً بنجاح.']);
    }

    public function next(NextPatientRequest $request, ClinicShift $clinicShift, ClinicVisitService $visitService): JsonResponse
    {
        $this->authorize('next', $clinicShift);

        ['finished' => $finished, 'called' => $called] = $visitService->advanceQueue($clinicShift, $request->currentVisitId());

        return response()->json([
            'message' => $called ? 'تم استدعاء المريض التالي للدخول.' : 'تم إنهاء زيارة المريض الحالي.',
            'data'    => [
                'finished' => $finished ? new VisitResource($finished) : null,
                'called'   => $called ? new VisitResource($called) : null,
            ],
        ]);
    }

    public function close(Request $request, ClinicShift $clinicShift): ClinicShiftResource
    {
        $this->authorize('close', $clinicShift);

        $updatedShift = DB::transaction(function () use ($request, $clinicShift): ClinicShift {
            $locked = ClinicShift::whereKey($clinicShift->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ShiftStatus::CLOSED) {
                return $locked->load(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);
            }

            $hasPatientInRoom = $locked->visits()
                ->where('status', VisitStatus::IN_CONSULTATION->value)
                ->lockForUpdate()
                ->exists();

            if ($hasPatientInRoom) {
                throw ValidationException::withMessages([
                    'status' => ['يوجد مريض داخل غرفة الكشف حالياً، يرجى إنهاء زيارته قبل إغلاق الوردية.'],
                ]);
            }

            $locked->update([
                'status'            => ShiftStatus::CLOSED,
                'actual_end_time'   => now(),
                'closed_by_user_id' => $request->user()?->id,
            ]);

            // من حجز أو تأخر ولم يدخل حتى الإغلاق فقد تغيّب، ولا يبقى موعده معلقاً
            $locked->visits()
                ->whereIn('status', [
                    VisitStatus::BOOKED->value,
                    VisitStatus::CONFIRMED->value,
                    VisitStatus::SKIPPED_LATE->value,
                ])
                ->update(['status' => VisitStatus::NO_SHOW->value]);

            return $locked->fresh(['medicalCenter', 'doctor.user', 'doctor.specialty', 'schedule']);
        });

        return (new ClinicShiftResource($updatedShift))
            ->additional(['message' => 'تم إغلاق وردية العيادة بنجاح.']);
    }
}