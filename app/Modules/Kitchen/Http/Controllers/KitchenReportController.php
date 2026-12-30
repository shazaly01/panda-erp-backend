<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kitchen\Http\Requests\KitchenReportRequest;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Services\KitchenReportService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class KitchenReportController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected KitchenReportService $reports
    ) {}

    public function quantities(KitchenReportRequest $request): JsonResponse
    {
        $this->authorize('viewReports', KitchenSection::class);

        return response()->json(['data' => $this->reports->quantities($request->validated(), $request->validated('group_by') ?? 'cook')]);
    }

    public function variance(KitchenReportRequest $request): JsonResponse
    {
        $this->authorize('viewReports', KitchenSection::class);

        return response()->json(['data' => $this->reports->variance($request->validated())]);
    }

    public function sectionCosts(KitchenReportRequest $request): JsonResponse
    {
        $this->authorize('viewReports', KitchenSection::class);

        return response()->json(['data' => $this->reports->sectionCosts($request->validated())]);
    }

    /**
     * يراه أيضاً من يسجّل التالف والضيافة، ليراجع ما سجّله
     */
    public function losses(KitchenReportRequest $request): JsonResponse
    {
        $this->authorize('viewAny', KitchenMovement::class);

        return response()->json(['data' => $this->reports->losses($request->validated())]);
    }

    public function alerts(KitchenReportRequest $request): JsonResponse
    {
        $this->authorize('viewReports', KitchenSection::class);

        return response()->json(['data' => $this->reports->alerts($request->validated())]);
    }
}
