<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Http\Requests\Doctor\StoreDoctorRequest;
use App\Modules\Clinic\Http\Requests\Doctor\UpdateDoctorRequest;
use App\Modules\Clinic\Http\Resources\DoctorResource;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Services\DoctorAvailabilityService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class DoctorController extends Controller
{
    use AuthorizesRequests;

    /** الفترات التي يستطيع الاستقبال الحجز فيها أو نقل موعد إليها. */
    public function availability(Request $request, Doctor $doctor, DoctorAvailabilityService $availability): JsonResponse
    {
        $centerId = (int) $request->validate(
            ['medical_center_id' => ['required', 'integer']],
            ['medical_center_id.required' => 'المركز الصحي مطلوب.']
        )['medical_center_id'];

        $this->authorize('createInCenter', [Visit::class, $centerId]);

        $slots = $doctor->is_active
            ? $availability->slotsFor(new Collection([$doctor]), $centerId, (int) config('clinic.staff_booking_days_ahead'))->get($doctor->id)
            : collect();

        return response()->json(['data' => $slots->values()]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Doctor::class);

        $actor = $request->user();
        $isPatient = $actor instanceof PatientAccount;

        $query = Doctor::query()
            ->with([
                'user',
                'specialty',
                'medicalCenters' => function ($q) use ($isPatient): void {
                    if ($isPatient) {
                        $q->where('clinic_centers.is_active', true)
                            ->wherePivot('is_active', true);
                    }
                },
            ])
            ->latest('id');

        if ($isPatient) {
            $query->where('is_active', true)
                ->whereHas('specialty', fn ($q) => $q->where('is_active', true));
        } elseif ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('specialty_id')) {
            $query->where('specialty_id', $request->integer('specialty_id'));
        }

        if ($request->filled('medical_center_id')) {
            $centerId = $request->integer('medical_center_id');
            $query->whereHas('medicalCenters', function ($q) use ($centerId, $isPatient): void {
                $q->where('clinic_centers.id', $centerId)
                    ->where('clinic_center_doctor.is_active', true);

                if ($isPatient) {
                    $q->where('clinic_centers.is_active', true);
                }
            });
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('license_number', 'like', "%{$term}%")
                    ->orWhere('title', 'like', "%{$term}%")
                    ->orWhereHas('user', function ($userQuery) use ($term): void {
                        $userQuery->where('full_name', 'like', "%{$term}%")
                            ->orWhere('phone', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%");
                    });
            });
        }

        if ($request->boolean('all')) {
            return DoctorResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return DoctorResource::collection($query->paginate($perPage));
    }

    public function store(StoreDoctorRequest $request): JsonResponse
    {
        $this->authorize('create', Doctor::class);

        $validated = $request->validated();
        $centers = $validated['centers'] ?? [];
        $doctorData = Arr::except($validated, ['centers']);

        $doctor = DB::transaction(function () use ($doctorData, $centers): Doctor {
            $doctor = Doctor::create($doctorData);

            if (! empty($centers)) {
                $this->syncDoctorCenters($doctor, $centers);
            }

            return $doctor->load(['user', 'specialty', 'medicalCenters']);
        });

        return (new DoctorResource($doctor))
            ->additional(['message' => 'تم إضافة ملف الطبيب بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Doctor $doctor): DoctorResource
    {
        $this->authorize('view', $doctor);

        if ($request->user() instanceof PatientAccount) {
            $doctor->load([
                'user',
                'specialty',
                'medicalCenters' => fn ($q) => $q->where('clinic_centers.is_active', true)
                    ->wherePivot('is_active', true),
                'schedules' => fn ($q) => $q->where('is_active', true)
                    ->whereHas('medicalCenter', fn ($cq) => $cq->where('is_active', true))
                    ->with('medicalCenter'),
            ]);
        } else {
            $doctor->load(['user', 'specialty', 'medicalCenters', 'schedules.medicalCenter']);
        }

        return new DoctorResource($doctor);
    }

    public function update(UpdateDoctorRequest $request, Doctor $doctor): DoctorResource
    {
        $this->authorize('update', $doctor);

        $validated = $request->validated();
        $hasCentersKey = array_key_exists('centers', $validated);
        $centers = $validated['centers'] ?? [];
        $doctorData = Arr::except($validated, ['centers']);

        $updatedDoctor = DB::transaction(function () use ($doctor, $doctorData, $hasCentersKey, $centers): Doctor {
            if (! empty($doctorData)) {
                $doctor->update($doctorData);
            }

            if ($hasCentersKey) {
                $this->syncDoctorCenters($doctor, $centers);
            }

            return $doctor->fresh(['user', 'specialty', 'medicalCenters']);
        });

        return (new DoctorResource($updatedDoctor))
            ->additional(['message' => 'تم تحديث بيانات الطبيب بنجاح.']);
    }

    public function destroy(Doctor $doctor): JsonResponse
    {
        $this->authorize('delete', $doctor);

        $hasOpenShifts = $doctor->shifts()
            ->whereIn('status', [
                ShiftStatus::SCHEDULED->value,
                ShiftStatus::ACTIVE->value,
                ShiftStatus::PAUSED->value,
            ])
            ->exists();

        if ($hasOpenShifts) {
            return response()->json([
                'message' => 'لا يمكن حذف ملف الطبيب لوجود ورديات مفتوحة أو مجدولة مرتبطة به.',
            ], 422);
        }

        $hasActiveVisits = $doctor->visits()
            ->whereNotIn('status', [
                VisitStatus::COMPLETED->value,
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->exists();

        if ($hasActiveVisits) {
            return response()->json([
                'message' => 'لا يمكن حذف ملف الطبيب لوجود زيارات نشطة مرتبطة به.',
            ], 422);
        }

        $doctor->delete();

        return response()->json([
            'message' => 'تم حذف ملف الطبيب بنجاح.',
        ]);
    }

    protected function syncDoctorCenters(Doctor $doctor, array $centers): void
    {
        $now = now();
        $incomingCenterIds = collect($centers)
            ->pluck('medical_center_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        DB::table('clinic_center_doctor')
            ->where('doctor_id', $doctor->id)
            ->whereNull('deleted_at')
            ->when(
                ! empty($incomingCenterIds),
                fn ($q) => $q->whereNotIn('medical_center_id', $incomingCenterIds)
            )
            ->update([
                'is_active'  => false,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);

        foreach ($centers as $centerItem) {
            $centerId = (int) $centerItem['medical_center_id'];

            $payload = [
                'room_number'          => $centerItem['room_number'] ?? null,
                'consultation_minutes' => $centerItem['consultation_minutes'] ?? null,
                'max_daily_bookings'   => $centerItem['max_daily_bookings'] ?? null,
                'is_active'            => array_key_exists('is_active', $centerItem) ? (bool) $centerItem['is_active'] : true,
                'deleted_at'           => null,
                'updated_at'           => $now,
            ];

            $existing = DB::table('clinic_center_doctor')
                ->where('doctor_id', $doctor->id)
                ->where('medical_center_id', $centerId)
                ->first();

            if ($existing) {
                DB::table('clinic_center_doctor')
                    ->where('id', $existing->id)
                    ->update($payload);
            } else {
                DB::table('clinic_center_doctor')->insert(array_merge($payload, [
                    'doctor_id'         => $doctor->id,
                    'medical_center_id' => $centerId,
                    'created_at'        => $now,
                ]));
            }
        }
    }
}