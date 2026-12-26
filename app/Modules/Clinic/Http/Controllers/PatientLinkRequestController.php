<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Http\Requests\Patient\ApprovePatientLinkRequest;
use App\Modules\Clinic\Http\Resources\PatientLinkRequestResource;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientLinkRequest;
use App\Modules\Clinic\Services\PatientLinkService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PatientLinkRequestController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly PatientLinkService $linkService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Patient::class);

        $requests = PatientLinkRequest::query()
            ->with(['account.selfProfile', 'patient' => fn ($query) => $query->withCount(['visits', 'medicalRecords']), 'reviewedBy'])
            ->whereHas('patient')
            ->where('status', (string) $request->input('status', PatientLinkRequest::PENDING))
            ->when($request->filled('for_patient_id'), fn ($query) => $query->forPatient($request->integer('for_patient_id')))
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return PatientLinkRequestResource::collection($requests);
    }

    public function approve(ApprovePatientLinkRequest $request, PatientLinkRequest $linkRequest): PatientLinkRequestResource
    {
        $this->authorize('update', $linkRequest->patient()->firstOrFail());

        $updated = $this->linkService->approve(
            $linkRequest,
            PatientRelationType::from($request->validated('relation_type')),
            $request->user()
        );

        return (new PatientLinkRequestResource($updated))
            ->additional(['message' => 'تم ربط ملف المريض بحساب التطبيق.']);
    }

    public function reject(Request $request, PatientLinkRequest $linkRequest): PatientLinkRequestResource
    {
        $this->authorize('update', $linkRequest->patient()->firstOrFail());

        return (new PatientLinkRequestResource($this->linkService->reject($linkRequest, $request->user())))
            ->additional(['message' => 'تم رفض طلب الربط.']);
    }
}
