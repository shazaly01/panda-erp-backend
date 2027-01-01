<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Clinic\Http\Requests\Visit\MoveVisitRequest;
use App\Modules\Clinic\Http\Requests\Visit\StoreVisitRequest;
use App\Modules\Clinic\Http\Requests\Visit\UpdateVisitRequest;
use App\Modules\Clinic\Http\Resources\VisitResource;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Services\ClinicVisitService;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VisitController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ClinicVisitService $visitService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Visit::class);

        $actor = $request->user();
        $query = Visit::query()
            ->with(['medicalCenter', 'shift', 'doctor.user', 'doctor.specialty', 'patient'])
            ->withCount(['medicalRecords' => fn ($records) => $records->visibleTo($actor)]);

        if ($actor instanceof PatientAccount) {
            $query->where(function ($q) use ($actor): void {
                $q->where('booked_by_account_id', $actor->id)
                    ->orWhereHas('patient', fn ($pq) => $pq->where('patient_account_id', $actor->id));
            });
        } elseif ($actor instanceof User) {
            ClinicCenterScope::applyCenterFilter($query, $actor);
            $query->withPendingLink()->with('answers.field');
        }

        if ($request->filled('medical_center_id')) {
            $query->where('medical_center_id', $request->integer('medical_center_id'));
        }

        if ($request->filled('clinic_shift_id')) {
            $query->where('clinic_shift_id', $request->integer('clinic_shift_id'));
        }

        if ($request->filled('doctor_id')) {
            $query->where('doctor_id', $request->integer('doctor_id'));
        }

        if ($request->filled('patient_id')) {
            $query->where('patient_id', $request->integer('patient_id'));
        }

        if ($request->filled('visit_date')) {
            $query->whereDate('visit_date', (string) $request->input('visit_date'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('visit_date', '>=', (string) $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('visit_date', '<=', (string) $request->input('to_date'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->boolean('active_queue')) {
            $query->activeQueue();
        }

        if ($actor instanceof User && $request->boolean('missing_card')) {
            $query->missingCard();
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('visit_code', 'like', "%{$term}%")
                    ->orWhere('queue_number', 'like', "%{$term}%")
                    ->orWhereHas('patient', fn ($pq) => $pq->search($term));
            });
        }

        if ($request->boolean('ordered_queue') || $request->boolean('active_queue')) {
            $query->orderedQueue();
        } else {
            $query->orderByDesc('visit_date')->orderByDesc('id');
        }

        if ($request->boolean('all')) {
            return VisitResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return VisitResource::collection($query->paginate($perPage));
    }

    public function store(StoreVisitRequest $request): JsonResponse
    {
        $this->authorize('create', Visit::class);

        $actor = $request->user();
        $data = $request->validated();

        if ($actor instanceof User) {
            $this->authorize('createInCenter', [Visit::class, (int) $data['medical_center_id']]);
        }

        $visit = $this->visitService->bookVisit($data, $actor);

        return (new VisitResource($visit))
            ->additional(['message' => 'تم تسجيل الحجز وإصدار رقم الطابور بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Visit $visit): VisitResource
    {
        $this->authorize('view', $visit);

        if ($request->user() instanceof User) {
            $visit->load('answers.field');
        }

        $visit->load([
            'medicalCenter',
            'shift',
            'doctor.user',
            'doctor.specialty',
            'patient',
            'medicalRecords' => fn ($records) => $records->visibleTo($request->user()),
        ]);

        return new VisitResource($visit);
    }

    public function update(UpdateVisitRequest $request, Visit $visit): VisitResource
    {
        $this->authorize('update', $visit);

        $updated = $this->visitService->updateDetails($visit, $request->validated(), $request->user());

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تحديث بيانات الزيارة بنجاح.']);
    }

    public function move(MoveVisitRequest $request, Visit $visit): VisitResource
    {
        $this->authorize('update', $visit);

        $updated = $this->visitService->moveVisit(
            $visit,
            (int) $request->validated('doctor_id'),
            (string) $request->validated('visit_date'),
            (int) $request->validated('schedule_id'),
            $request->user()
        );

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تغيير الموعد بنجاح.']);
    }

    public function confirm(Visit $visit): VisitResource
    {
        $this->authorize('confirm', $visit);

        $updated = $this->visitService->confirmByPatient($visit);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تأكيد الحجز بنجاح.']);
    }

    public function checkIn(Visit $visit): VisitResource
    {
        $this->authorize('checkIn', $visit);

        $updated = $this->visitService->checkIn($visit);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تأكيد حضور المريض وإدراجه في طابور الانتظار.']);
    }

    public function callNext(Visit $visit): VisitResource
    {
        $this->authorize('callNext', $visit);

        $updated = $this->visitService->callNext($visit);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم استدعاء المريض للدخول إلى غرفة الكشف.']);
    }

    public function sendToLab(Request $request, Visit $visit): VisitResource
    {
        $this->authorize('sendToLab', $visit);

        $validated = $request->validate([
            'doctor_notes' => ['nullable', 'string'],
        ]);

        $updated = $this->visitService->sendToLab($visit, $validated['doctor_notes'] ?? null);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تحويل المريض إلى المعمل / الأشعة بنجاح.']);
    }

    public function readyForReview(Visit $visit): VisitResource
    {
        $this->authorize('readyForReview', $visit);

        $updated = $this->visitService->markReadyForReview($visit);

        return (new VisitResource($updated))
            ->additional(['message' => 'تمت إعادة المريض بأولوية المراجعة إلى طابور الطبيب.']);
    }

    public function skipLate(Visit $visit): VisitResource
    {
        $this->authorize('skipLate', $visit);

        $updated = $this->visitService->skipLate($visit);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تأجيل دور المريض كمتأخر لحين حضوره.']);
    }

    public function complete(UpdateVisitRequest $request, Visit $visit): VisitResource
    {
        $this->authorize('complete', $visit);

        $updated = $this->visitService->complete($visit, $request->validated(), $request->user());

        return (new VisitResource($updated))
            ->additional(['message' => 'تم إنهاء الكشف واعتماد الزيارة بنجاح.']);
    }

    public function cancel(Request $request, Visit $visit): VisitResource
    {
        $this->authorize('cancel', $visit);

        $validated = $request->validate([
            'cancelled_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->visitService->cancel($visit, $validated['cancelled_reason'] ?? null);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم إلغاء الزيارة بنجاح.']);
    }

    public function reorder(Request $request, Visit $visit): VisitResource
    {
        $this->authorize('reorder', $visit);

        $validated = $request->validate([
            'sort_order' => ['required', 'numeric'],
        ], [
            'sort_order.required' => 'قيمة الترتيب الجديدة مطلوبة.',
            'sort_order.numeric'  => 'قيمة الترتيب يجب أن تكون رقماً.',
        ]);

        $updated = $this->visitService->reorder($visit, (float) $validated['sort_order']);

        return (new VisitResource($updated))
            ->additional(['message' => 'تم تحديث ترتيب المريض في الطابور بنجاح.']);
    }
}