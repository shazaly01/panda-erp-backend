<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Shareholding\Services\ShareholdingReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShareholdingReportController extends Controller
{
    use ReportsAccountingErrors;

    public function __construct(
        protected ShareholdingReportService $service
    ) {}

    public function summary(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('shareholding.reports.view'), 403);

        return response()->json(['data' => $this->accounting(fn (): array => $this->service->summary())]);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('shareholding.reports.view'), 403);

        return response()->json(['data' => $this->service->reconciliation()]);
    }
}
