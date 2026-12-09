<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Http\Requests\Patient\StorePatientRequest;
use App\Modules\Clinic\Http\Requests\Patient\UpdatePatientRequest;
use App\Modules\Clinic\Http\Resources\PatientHistoryResource;
use App\Modules\Clinic\Http\Resources\PatientResource;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Core\Services\SequenceService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class PatientController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SequenceService $sequenceService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Patient::class);

        $actor = $request->user();
        $query = Patient::query()
            ->withCount(['visits', 'medicalRecords'])
            ->latest('id');

        if ($actor instanceof PatientAccount) {
            $query->where('patient_account_id', $actor->id);
        } elseif ($request->filled('patient_account_id')) {
            $query->where('patient_account_id', $request->integer('patient_account_id'));
        }

        if ($request->filled('gender')) {
            $query->where('gender', (string) $request->input('gender'));
        }

        if ($request->filled('blood_type')) {
            $query->where('blood_type', (string) $request->input('blood_type'));
        }

        if ($request->filled('search')) {
            $query->search((string) $request->input('search'));
        }

        if ($request->boolean('all')) {
            return PatientResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return PatientResource::collection($query->paginate($perPage));
    }

    public function store(StorePatientRequest $request): JsonResponse
    {
        $this->authorize('create', Patient::class);

        $actor = $request->user();
        $data = $request->validated();

        $patient = DB::transaction(function () use ($data, $actor): Patient {
            $data['file_number'] = $this->sequenceService->generateNumber('clinic_patient_file');

            if ($actor instanceof PatientAccount) {
                $data['patient_account_id'] = $actor->id;
                $data['relation_type'] = $data['relation_type'] ?? PatientRelationType::OTHER->value;
                $data['created_by_user_id'] = null;
            } else {
                $data['created_by_user_id'] = $actor?->id;
                $data['relation_type'] = $data['relation_type'] ?? PatientRelationType::SELF->value;
            }

            return Patient::create($data);
        });

        return (new PatientResource($patient))
            ->additional(['message' => 'تم فتح ملف المريض بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Patient $patient): PatientResource
    {
        $this->authorize('view', $patient);

        $patient->loadCount(['visits', 'medicalRecords']);

        return new PatientResource($patient);
    }

    public function history(Patient $patient): PatientHistoryResource
    {
        $this->authorize('view', $patient);

        $patient->load([
            'visits' => function ($query): void {
                $query->with(['medicalCenter', 'doctor.user', 'doctor.specialty', 'medicalRecords'])
                    ->orderByDesc('visit_date')
                    ->orderByDesc('id');
            },
            'medicalRecords' => function ($query): void {
                $query->with(['medicalCenter', 'doctor.user', 'visit'])
                    ->orderByDesc('record_date')
                    ->orderByDesc('id');
            },
        ]);

        return new PatientHistoryResource($patient);
    }

    public function update(UpdatePatientRequest $request, Patient $patient): PatientResource
    {
        $this->authorize('update', $patient);

        $patient->update($request->validated());

        return (new PatientResource($patient->fresh()))
            ->additional(['message' => 'تم تحديث بيانات ملف المريض بنجاح.']);
    }

    public function destroy(Patient $patient): JsonResponse
    {
        $this->authorize('delete', $patient);

        $hasActiveVisits = $patient->visits()
            ->whereNotIn('status', [
                VisitStatus::COMPLETED->value,
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->exists();

        if ($hasActiveVisits) {
            return response()->json([
                'message' => 'لا يمكن حذف ملف المريض لوجود زيارات نشطة مرتبطة به.',
            ], 422);
        }

        $patient->delete();

        return response()->json([
            'message' => 'تم حذف ملف المريض بنجاح.',
        ]);
    }
}