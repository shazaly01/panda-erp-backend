<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Http\Requests\Patient\StorePatientRequest;
use App\Modules\Clinic\Http\Requests\Patient\UpdatePatientRequest;
use App\Modules\Clinic\Http\Resources\PatientHistoryResource;
use App\Modules\Clinic\Http\Resources\PatientResource;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Services\PatientLinkService;
use App\Modules\Core\Services\SequenceService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PatientController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly PatientLinkService $linkService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Patient::class);

        $actor = $request->user();
        $query = Patient::query()
            ->withCount(['visits', 'medicalRecords' => fn ($records) => $records->visibleTo($actor)])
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
            if ($actor instanceof PatientAccount) {
                $relationType = (string) ($data['relation_type'] ?? PatientRelationType::OTHER->value);

                if ($relationType === PatientRelationType::SELF->value) {
                    $hasSelfProfile = Patient::where('patient_account_id', $actor->id)
                        ->where('relation_type', PatientRelationType::SELF->value)
                        ->exists();

                    if ($hasSelfProfile) {
                        throw ValidationException::withMessages([
                            'relation_type' => ['يوجد ملف شخصي أساسي (صاحب الحساب) مسجل مسبقاً لهذا الحساب.'],
                        ]);
                    }
                }

                $data['patient_account_id'] = $actor->id;
                $data['relation_type'] = $relationType;
                $data['created_by_user_id'] = null;
            } else {
                $data['created_by_user_id'] = $actor?->id;
                $data['relation_type'] = $data['relation_type'] ?? PatientRelationType::SELF->value;
            }

            $data['file_number'] = $this->sequenceService->generateNumber('clinic_patient_file');

            $patient = Patient::create($data);
            $this->linkService->requestForMatchingAccount($patient);

            return $patient;
        });

        return (new PatientResource($patient))
            ->additional(['message' => 'تم فتح ملف المريض بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Patient $patient): PatientResource
    {
        $this->authorize('view', $patient);

        $actor = $request->user();
        $patient->loadCount(['visits', 'medicalRecords' => fn ($records) => $records->visibleTo($actor)]);

        return new PatientResource($patient);
    }

    public function history(Request $request, Patient $patient): PatientHistoryResource
    {
        $this->authorize('view', $patient);

        $actor = $request->user();
        $patient->load([
            'visits' => function ($query) use ($actor): void {
                $query->with(['medicalCenter', 'doctor.user', 'doctor.specialty', 'medicalRecords' => fn ($records) => $records->visibleTo($actor)])
                    ->when($actor instanceof User, fn ($visits) => $visits->with('answers.field'))
                    ->orderByDesc('visit_date')
                    ->orderByDesc('id');
            },
            'medicalRecords' => function ($query) use ($actor): void {
                $query->with(['medicalCenter', 'doctor.user', 'visit'])
                    ->visibleTo($actor)
                    ->orderByDesc('record_date')
                    ->orderByDesc('id');
            },
        ]);

        return new PatientHistoryResource($patient);
    }

    public function update(UpdatePatientRequest $request, Patient $patient): PatientResource
    {
        $this->authorize('update', $patient);

        $actor = $request->user();
        $data = $request->validated();

        if ($actor instanceof PatientAccount) {
            unset($data['medical_alerts'], $data['chronic_diseases'], $data['notes'], $data['birth_date_is_approximate']);

            if (array_key_exists('relation_type', $data)) {
                $newRelation = (string) $data['relation_type'];
                $currentRelation = $patient->relation_type?->value;

                if ($currentRelation === PatientRelationType::SELF->value && $newRelation !== PatientRelationType::SELF->value) {
                    throw ValidationException::withMessages([
                        'relation_type' => ['لا يمكن تغيير صلة القرابة للملف الأساسي لصاحب الحساب.'],
                    ]);
                }

                if ($currentRelation !== PatientRelationType::SELF->value && $newRelation === PatientRelationType::SELF->value) {
                    $hasSelfProfile = Patient::where('patient_account_id', $actor->id)
                        ->where('id', '!=', $patient->id)
                        ->where('relation_type', PatientRelationType::SELF->value)
                        ->exists();

                    if ($hasSelfProfile) {
                        throw ValidationException::withMessages([
                            'relation_type' => ['يوجد ملف شخصي أساسي (صاحب الحساب) مسجل مسبقاً لهذا الحساب.'],
                        ]);
                    }
                }
            }
        }

        // تاريخ ميلاد جديد كُتب كما هو، لا محسوباً من العمر
        if (array_key_exists('birth_date', $data) && ! array_key_exists('birth_date_is_approximate', $data)
            && $data['birth_date'] !== $patient->birth_date?->toDateString()) {
            $data['birth_date_is_approximate'] = false;
        }

        DB::transaction(function () use ($patient, $data): void {
            $patient->update($data);

            if ($patient->wasChanged('phone')) {
                $this->linkService->requestForMatchingAccount($patient);
            }
        });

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