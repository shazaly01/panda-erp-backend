<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Http\Requests\DoctorSchedule\StoreDoctorScheduleRequest;
use App\Modules\Clinic\Http\Requests\DoctorSchedule\UpdateDoctorScheduleRequest;
use App\Modules\Clinic\Http\Resources\DoctorScheduleResource;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DoctorScheduleController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', DoctorSchedule::class);

        $actor = $request->user();
        $isPatient = $actor instanceof PatientAccount;

        $query = DoctorSchedule::query()
            ->with(['medicalCenter', 'doctor.user', 'doctor.specialty'])
            ->orderBy('day_of_week')
            ->orderBy('start_time');

        if ($isPatient) {
            $query->where('is_active', true)
                ->whereHas('medicalCenter', fn ($q) => $q->where('is_active', true))
                ->whereHas('doctor', fn ($q) => $q->where('is_active', true));
        } else {
            if ($actor instanceof User) {
                ClinicCenterScope::applyCenterFilter($query, $actor);
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
        }

        if ($request->filled('medical_center_id')) {
            $query->where('medical_center_id', $request->integer('medical_center_id'));
        }

        if ($request->filled('doctor_id')) {
            $query->where('doctor_id', $request->integer('doctor_id'));
        }

        if ($request->filled('day_of_week')) {
            $query->where('day_of_week', $request->integer('day_of_week'));
        }

        if ($request->boolean('all')) {
            return DoctorScheduleResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return DoctorScheduleResource::collection($query->paginate($perPage));
    }

    public function store(StoreDoctorScheduleRequest $request): JsonResponse
    {
        $this->authorize('create', DoctorSchedule::class);

        $data = $request->validated();
        $centerId = (int) $data['medical_center_id'];

        $this->authorize('createInCenter', [DoctorSchedule::class, $centerId]);

        $this->validateDoctorCenterAndOverlap(
            $centerId,
            (int) $data['doctor_id'],
            (int) $data['day_of_week'],
            (string) $data['start_time'],
            (string) $data['end_time'],
            (bool) ($data['is_active'] ?? true)
        );

        $schedule = DoctorSchedule::create($data);
        $schedule->load(['medicalCenter', 'doctor.user', 'doctor.specialty']);

        return (new DoctorScheduleResource($schedule))
            ->additional(['message' => 'تم إضافة موعد دوام الطبيب بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(DoctorSchedule $doctorSchedule): DoctorScheduleResource
    {
        $this->authorize('view', $doctorSchedule);

        $doctorSchedule->load(['medicalCenter', 'doctor.user', 'doctor.specialty']);

        return new DoctorScheduleResource($doctorSchedule);
    }

    public function update(UpdateDoctorScheduleRequest $request, DoctorSchedule $doctorSchedule): DoctorScheduleResource
    {
        $this->authorize('update', $doctorSchedule);

        $data = $request->validated();

        $centerId = (int) ($data['medical_center_id'] ?? $doctorSchedule->medical_center_id);
        if ($centerId !== (int) $doctorSchedule->medical_center_id) {
            $this->authorize('createInCenter', [DoctorSchedule::class, $centerId]);
        }

        $doctorId = (int) ($data['doctor_id'] ?? $doctorSchedule->doctor_id);
        $dayOfWeek = (int) ($data['day_of_week'] ?? $doctorSchedule->day_of_week);
        $startTime = substr((string) ($data['start_time'] ?? $doctorSchedule->start_time), 0, 5);
        $endTime = substr((string) ($data['end_time'] ?? $doctorSchedule->end_time), 0, 5);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $doctorSchedule->is_active;

        if ($endTime <= $startTime) {
            throw ValidationException::withMessages([
                'end_time' => ['وقت النهاية يجب أن يكون بعد وقت البداية.'],
            ]);
        }

        $this->validateDoctorCenterAndOverlap(
            $centerId,
            $doctorId,
            $dayOfWeek,
            $startTime,
            $endTime,
            $isActive,
            $doctorSchedule->id
        );

        $doctorSchedule->update($data);

        return (new DoctorScheduleResource($doctorSchedule->fresh(['medicalCenter', 'doctor.user', 'doctor.specialty'])))
            ->additional(['message' => 'تم تحديث موعد دوام الطبيب بنجاح.']);
    }

    public function destroy(DoctorSchedule $doctorSchedule): JsonResponse
    {
        $this->authorize('delete', $doctorSchedule);

        $hasOpenShifts = $doctorSchedule->shifts()
            ->whereIn('status', [
                ShiftStatus::SCHEDULED->value,
                ShiftStatus::ACTIVE->value,
                ShiftStatus::PAUSED->value,
            ])
            ->exists();

        if ($hasOpenShifts) {
            return response()->json([
                'message' => 'لا يمكن حذف جدول الدوام لوجود ورديات مفتوحة أو مجدولة مرتبطة به.',
            ], 422);
        }

        $doctorSchedule->delete();

        return response()->json([
            'message' => 'تم حذف موعد دوام الطبيب بنجاح.',
        ]);
    }

    protected function validateDoctorCenterAndOverlap(
        int $centerId,
        int $doctorId,
        int $dayOfWeek,
        string $startTime,
        string $endTime,
        bool $isActive,
        ?int $ignoreId = null
    ): void {
        $isAssignedToCenter = DB::table('clinic_center_doctor')
            ->where('medical_center_id', $centerId)
            ->where('doctor_id', $doctorId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $isAssignedToCenter) {
            throw ValidationException::withMessages([
                'medical_center_id' => ['الطبيب غير مرتبط بهذا المركز الصحي أو ارتباطه غير مفعّل.'],
            ]);
        }

        if (! $isActive) {
            return;
        }

        $hasOverlap = DoctorSchedule::where('doctor_id', $doctorId)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_active', true)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->exists();

        if ($hasOverlap) {
            throw ValidationException::withMessages([
                'start_time' => ['يوجد تعارض في أوقات الدوام لنفس الطبيب في هذا اليوم.'],
            ]);
        }
    }
}