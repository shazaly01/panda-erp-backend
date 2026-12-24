<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Visit\StorePatientVisitRequest;
use App\Modules\Clinic\Http\Resources\VisitResource;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Services\ClinicVisitService;
use App\Modules\Clinic\Services\PatientQueueService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientVisitController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ClinicVisitService $visitService,
        private readonly PatientQueueService $queueService
    ) {}

    public function store(StorePatientVisitRequest $request): JsonResponse
    {
        $this->authorize('create', Visit::class);

        $visit = $this->visitService->bookVisit($request->validated(), $request->user());

        return (new VisitResource($visit))
            ->additional(['message' => 'تم تسجيل الحجز وإصدار رقم الطابور بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function live(Visit $visit): JsonResponse
    {
        $this->authorize('view', $visit);

        return response()->json(['data' => $this->queueService->live($visit)]);
    }

    public function cancel(Request $request, Visit $visit): VisitResource
    {
        $this->authorize('cancel', $visit);

        $validated = $request->validate([
            'cancelled_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->visitService->cancelByPatient($visit, $validated['cancelled_reason'] ?? null);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم إلغاء الموعد بنجاح.']);
    }
}
