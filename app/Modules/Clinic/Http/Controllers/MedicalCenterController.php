<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Http\Requests\MedicalCenter\StoreMedicalCenterRequest;
use App\Modules\Clinic\Http\Requests\MedicalCenter\SyncCenterStaffRequest;
use App\Modules\Clinic\Http\Requests\MedicalCenter\UpdateMedicalCenterRequest;
use App\Modules\Clinic\Http\Resources\MedicalCenterResource;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class MedicalCenterController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', MedicalCenter::class);

        $actor = $request->user();
        $query = MedicalCenter::query()->latest('id');

        if ($actor instanceof PatientAccount) {
            $query->where('is_active', true);
        } elseif ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('type')) {
            $query->where('type', (string) $request->input('type'));
        }

        if ($request->filled('city')) {
            $query->where('city', 'like', '%' . trim((string) $request->input('city')) . '%');
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('english_name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%");
            });
        }

        if ($request->boolean('all')) {
            return MedicalCenterResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return MedicalCenterResource::collection($query->paginate($perPage));
    }

    public function store(StoreMedicalCenterRequest $request): JsonResponse
    {
        $this->authorize('create', MedicalCenter::class);

        $data = $request->validated();
        $data['created_by'] = $request->user()?->id;

        $medicalCenter = MedicalCenter::create($data);

        return (new MedicalCenterResource($medicalCenter))
            ->additional(['message' => 'تم إضافة المركز الصحي بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, MedicalCenter $medicalCenter): MedicalCenterResource
    {
        $this->authorize('view', $medicalCenter);

        if ($request->user() instanceof PatientAccount) {
            $medicalCenter->load([
                'doctors' => function ($query): void {
                    $query->where('clinic_doctors.is_active', true)
                        ->wherePivot('is_active', true)
                        ->with(['user', 'specialty']);
                },
                'schedules' => fn ($query) => $query->where('is_active', true),
            ]);
        } else {
            $medicalCenter->load(['doctors.user', 'doctors.specialty', 'schedules']);
            $this->attachCenterStaffRelation($medicalCenter);
        }

        return new MedicalCenterResource($medicalCenter);
    }

    public function update(UpdateMedicalCenterRequest $request, MedicalCenter $medicalCenter): MedicalCenterResource
    {
        $this->authorize('update', $medicalCenter);

        $medicalCenter->update($request->validated());

        return (new MedicalCenterResource($medicalCenter->fresh()))
            ->additional(['message' => 'تم تحديث بيانات المركز الصحي بنجاح.']);
    }

    public function syncStaff(SyncCenterStaffRequest $request, MedicalCenter $medicalCenter): MedicalCenterResource
    {
        $this->authorize('update', $medicalCenter);

        $staffItems = $request->validated()['staff'];

        DB::transaction(function () use ($medicalCenter, $staffItems): void {
            $now = now();
            $incomingUserIds = collect($staffItems)
                ->pluck('user_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            DB::table('clinic_center_staff')
                ->where('medical_center_id', $medicalCenter->id)
                ->whereNull('deleted_at')
                ->when(
                    ! empty($incomingUserIds),
                    fn ($q) => $q->whereNotIn('user_id', $incomingUserIds)
                )
                ->update([
                    'is_active'  => false,
                    'deleted_at' => $now,
                    'updated_at' => $now,
                ]);

            foreach ($staffItems as $item) {
                $userId = (int) $item['user_id'];

                $payload = [
                    'staff_role' => trim((string) $item['staff_role']),
                    'is_active'  => array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true,
                    'deleted_at' => null,
                    'updated_at' => $now,
                ];

                $existing = DB::table('clinic_center_staff')
                    ->where('medical_center_id', $medicalCenter->id)
                    ->where('user_id', $userId)
                    ->first();

                if ($existing) {
                    DB::table('clinic_center_staff')
                        ->where('id', $existing->id)
                        ->update($payload);
                } else {
                    DB::table('clinic_center_staff')->insert(array_merge($payload, [
                        'medical_center_id' => $medicalCenter->id,
                        'user_id'           => $userId,
                        'created_at'        => $now,
                    ]));
                }
            }
        });

        $medicalCenter->refresh();
        $this->attachCenterStaffRelation($medicalCenter);

        return (new MedicalCenterResource($medicalCenter))
            ->additional(['message' => 'تم تحديث طاقم المركز الصحي بنجاح.']);
    }

    public function destroy(MedicalCenter $medicalCenter): JsonResponse
    {
        $this->authorize('delete', $medicalCenter);

        $hasOpenShifts = $medicalCenter->shifts()
            ->whereIn('status', [
                ShiftStatus::SCHEDULED->value,
                ShiftStatus::ACTIVE->value,
                ShiftStatus::PAUSED->value,
            ])
            ->exists();

        if ($hasOpenShifts) {
            return response()->json([
                'message' => 'لا يمكن حذف المركز الصحي لوجود ورديات مفتوحة أو مجدولة مرتبطة به.',
            ], 422);
        }

        $hasActiveVisits = $medicalCenter->visits()
            ->whereNotIn('status', [
                VisitStatus::COMPLETED->value,
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->exists();

        if ($hasActiveVisits) {
            return response()->json([
                'message' => 'لا يمكن حذف المركز الصحي لوجود زيارات نشطة مرتبطة به.',
            ], 422);
        }

        $medicalCenter->delete();

        return response()->json([
            'message' => 'تم حذف المركز الصحي بنجاح.',
        ]);
    }

    protected function attachCenterStaffRelation(MedicalCenter $medicalCenter): void
    {
        $staff = DB::table('clinic_center_staff')
            ->join('users', 'users.id', '=', 'clinic_center_staff.user_id')
            ->where('clinic_center_staff.medical_center_id', $medicalCenter->id)
            ->whereNull('clinic_center_staff.deleted_at')
            ->whereNull('users.deleted_at')
            ->orderBy('users.full_name')
            ->get([
                'clinic_center_staff.id as assignment_id',
                'clinic_center_staff.user_id',
                'clinic_center_staff.staff_role',
                'clinic_center_staff.is_active',
                'users.full_name',
                'users.username',
                'users.phone',
                'users.email',
                'users.status as user_status',
            ]);

        $medicalCenter->setRelation('staff', $staff);
    }
}