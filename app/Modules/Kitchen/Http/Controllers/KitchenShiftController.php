<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kitchen\Http\Requests\HandoverRequest;
use App\Modules\Kitchen\Http\Requests\KitchenReportRequest;
use App\Modules\Kitchen\Http\Resources\KitchenShiftResource;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenShift;
use App\Modules\Kitchen\Services\HandoverService;
use App\Modules\Kitchen\Services\KitchenReportService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class KitchenShiftController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected HandoverService $service
    ) {}

    public function index(KitchenReportRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', KitchenShift::class);

        $filters = $request->validated();
        $shifts = KitchenShift::query()
            ->with(['cook', 'section'])
            ->when(! empty($filters['section_id']), fn ($q) => $q->where('section_id', $filters['section_id']))
            ->when(! empty($filters['cook_id']), fn ($q) => $q->where('cook_id', $filters['cook_id']))
            ->when(! empty($filters['date_from']), fn ($q) => $q->where(fn ($w) => $w->whereNull('closed_at')->orWhere('closed_at', '>=', Carbon::parse($filters['date_from'])->startOfDay())))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('opened_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->latest('id')
            ->paginate($filters['per_page'] ?? 15);

        return KitchenShiftResource::collection($shifts);
    }

    public function show(KitchenShift $shift, KitchenReportService $reports): JsonResponse
    {
        $this->authorize('view', $shift);

        return $this->withLines($shift, $reports);
    }

    /**
     * استلام أو تسليم أو جرد أو إنهاء العمل
     */
    public function handover(HandoverRequest $request, KitchenSection $section, KitchenReportService $reports): JsonResponse
    {
        $this->authorize('create', KitchenShift::class);

        $result = $this->service->handover($section, $request->validated(), $request->user()->id);
        $closed = $result['closed'];

        return response()->json([
            'message' => match (true) {
                $result['opened'] === null => 'انتهى العمل في القسم.',
                $closed === null => 'تم الاستلام.',
                $closed->cook_id === $result['opened']->cook_id => 'تم الجرد.',
                default => 'تم التسليم.',
            },
            // نتيجة الجرد لمن يحق له رؤية التقارير فقط
            'data' => $closed !== null && $request->user()->can('view', $closed)
                ? ['shift' => new KitchenShiftResource($closed->load(['cook', 'section'])), 'lines' => $reports->shiftLines($closed)]
                : null,
        ], 201);
    }

    /**
     * تصحيح جرد آخر وردية مغلقة
     */
    public function correct(HandoverRequest $request, KitchenShift $shift, KitchenReportService $reports): JsonResponse
    {
        $this->authorize('update', $shift);

        return $this->withLines($this->service->correct($shift, $request->validated('counts')), $reports, 'تم تصحيح الجرد.');
    }

    public function changeCook(HandoverRequest $request, KitchenShift $shift): KitchenShiftResource
    {
        $this->authorize('update', $shift);

        return (new KitchenShiftResource($this->service->changeCook($shift, Cook::query()->findOrFail($request->validated('cook_id')))))
            ->additional(['message' => 'تم تغيير الطباخ.']);
    }

    protected function withLines(KitchenShift $shift, KitchenReportService $reports, ?string $message = null): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $message,
            'data'    => [
                'shift' => new KitchenShiftResource($shift->load(['cook', 'section', 'opener', 'closer'])),
                'lines' => $reports->shiftLines($shift),
            ],
        ]));
    }
}
