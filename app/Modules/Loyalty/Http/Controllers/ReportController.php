<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Services\LoyaltyReportService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ReportController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected LoyaltyReportService $reports
    ) {}

    public function offers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->offers(...$this->period($request))]);
    }

    public function liability(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->liability(...$this->period($request))]);
    }

    public function review(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->review(...$this->period($request))]);
    }

    /**
     * الفترة المطلوبة، والشهر الحالي إن لم تُحدد
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    protected function period(Request $request): array
    {
        $this->authorize('viewReports', LoyaltySettings::class);

        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        return [
            Carbon::parse($data['date_from'] ?? now()->startOfMonth())->startOfDay(),
            Carbon::parse($data['date_to'] ?? now())->endOfDay(),
        ];
    }
}
