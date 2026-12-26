<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Clinic\Http\Requests\MedicalRecord\StoreMedicalRecordRequest;
use App\Modules\Clinic\Http\Requests\MedicalRecord\VerifyMedicalRecordRequest;
use App\Modules\Clinic\Http\Resources\MedicalRecordResource;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Services\MedicalRecordService;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MedicalRecordController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly MedicalRecordService $medicalRecordService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', MedicalRecord::class);

        $actor = $request->user();
        $query = MedicalRecord::query()
            ->with(['patient', 'visit', 'medicalCenter', 'doctor.user'])
            ->visibleTo($actor)
            ->orderByDesc('record_date')
            ->orderByDesc('id');

        if ($actor instanceof PatientAccount) {
            $query->where(function ($q) use ($actor): void {
                $q->where('uploaded_by_account_id', $actor->id)
                    ->orWhereHas('patient', fn ($pq) => $pq->where('patient_account_id', $actor->id));
            });
        } elseif ($actor instanceof User) {
            ClinicCenterScope::applyCenterFilter($query, $actor, 'medical_center_id', true);
        }

        if ($request->filled('patient_id')) {
            $query->where('patient_id', $request->integer('patient_id'));
        }

        if ($request->filled('visit_id')) {
            $query->where('visit_id', $request->integer('visit_id'));
        }

        if ($request->filled('medical_center_id')) {
            $query->where('medical_center_id', $request->integer('medical_center_id'));
        }

        if ($request->filled('doctor_id')) {
            $query->where('doctor_id', $request->integer('doctor_id'));
        }

        if ($request->filled('category')) {
            $query->byCategory((string) $request->input('category'));
        }

        if ($request->filled('verification_status')) {
            $query->where('verification_status', (string) $request->input('verification_status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('record_date', '>=', (string) $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('record_date', '<=', (string) $request->input('to_date'));
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('title', 'like', "%{$term}%")
                    ->orWhere('quick_notes', 'like', "%{$term}%");
            });
        }

        if ($request->boolean('all')) {
            return MedicalRecordResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return MedicalRecordResource::collection($query->paginate($perPage));
    }

    public function store(StoreMedicalRecordRequest $request): JsonResponse
    {
        $this->authorize('create', MedicalRecord::class);

        $actor = $request->user();
        $data = $request->validated();

        if ($actor instanceof PatientAccount) {
            $ownsPatient = Patient::whereKey((int) $data['patient_id'])
                ->where('patient_account_id', $actor->id)
                ->exists();

            if (! $ownsPatient) {
                throw ValidationException::withMessages([
                    'patient_id' => ['ملف المريض المحدد لا يتبع لحسابك.'],
                ]);
            }
        }

        $record = $this->medicalRecordService->store($data, $request->file('file'), $actor);

        return (new MedicalRecordResource($record))
            ->additional(['message' => 'تم رفع وأرشفة المستند الطبي بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(MedicalRecord $medicalRecord): MedicalRecordResource
    {
        $this->authorize('view', $medicalRecord);

        $medicalRecord->load(['patient', 'visit', 'medicalCenter', 'doctor.user', 'verifiedByUser']);

        return new MedicalRecordResource($medicalRecord);
    }

    public function verify(VerifyMedicalRecordRequest $request, MedicalRecord $medicalRecord): MedicalRecordResource
    {
        $this->authorize('verify', $medicalRecord);

        $updated = $this->medicalRecordService->verify($medicalRecord, $request->validated(), $request->user());

        return (new MedicalRecordResource($updated))
            ->additional(['message' => 'تم تحديث حالة اعتماد المستند الطبي بنجاح.']);
    }

    public function preview(MedicalRecord $medicalRecord): StreamedResponse
    {
        $this->authorize('download', $medicalRecord);

        return $this->medicalRecordService->streamFile($medicalRecord, false);
    }

    public function download(MedicalRecord $medicalRecord): StreamedResponse
    {
        $this->authorize('download', $medicalRecord);

        return $this->medicalRecordService->streamFile($medicalRecord, true);
    }

    public function destroy(MedicalRecord $medicalRecord): JsonResponse
    {
        $this->authorize('delete', $medicalRecord);

        $this->medicalRecordService->delete($medicalRecord);

        return response()->json([
            'message' => 'تم حذف المستند من الأرشيف الطبي بنجاح.',
        ]);
    }
}