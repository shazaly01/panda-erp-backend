<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Enums\DistributionStatus;
use App\Modules\Shareholding\Http\Requests\ApproveDistributionRequest;
use App\Modules\Shareholding\Http\Requests\CalculateDistributionRequest;
use App\Modules\Shareholding\Http\Requests\CancelDistributionRequest;
use App\Modules\Shareholding\Http\Requests\PayDividendsRequest;
use App\Modules\Shareholding\Http\Resources\SurplusDistributionResource;
use App\Modules\Shareholding\Models\SurplusDistribution;
use App\Modules\Shareholding\Services\SurplusDistributionService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SurplusDistributionController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function __construct(
        protected SurplusDistributionService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SurplusDistribution::class);

        $distributions = SurplusDistribution::query()
            ->with(['fiscalYear', 'policy'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return SurplusDistributionResource::collection($distributions);
    }

    /**
     * احتساب وحفظ كمسودة، وتكراره للسنة نفسها يحدّث المسودة
     */
    public function store(CalculateDistributionRequest $request): JsonResponse
    {
        $this->authorize('create', SurplusDistribution::class);

        $data = $request->validated();
        $distribution = $this->accounting(fn (): SurplusDistribution => $this->service->saveDraft(
            FiscalYear::findOrFail($data['fiscal_year_id']),
            isset($data['opening_deficit']) ? (float) $data['opening_deficit'] : null
        ));

        return $this->resource($distribution)
            ->additional(['message' => 'تم احتساب التوزيع. راجعه ثم اعتمده بقرار الجمعية العمومية.', 'warnings' => $this->service->blockers($distribution)])
            ->response()
            ->setStatusCode($distribution->wasRecentlyCreated ? 201 : 200);
    }

    public function show(SurplusDistribution $distribution): SurplusDistributionResource
    {
        $this->authorize('view', $distribution);

        return $this->resource($distribution)->additional([
            'warnings' => $distribution->status === DistributionStatus::Draft ? $this->service->blockers($distribution) : [],
        ]);
    }

    public function approve(ApproveDistributionRequest $request, SurplusDistribution $distribution): SurplusDistributionResource
    {
        $this->authorize('approve', $distribution);

        $approved = $this->accounting(fn (): SurplusDistribution => $this->service->approve($distribution, $request->validated()));

        return $this->resource($approved)->additional(['message' => 'تم اعتماد التوزيع وإثباته في الحسابات.']);
    }

    public function cancel(CancelDistributionRequest $request, SurplusDistribution $distribution): SurplusDistributionResource
    {
        $this->authorize('cancel', $distribution);

        $cancelled = $this->accounting(fn (): SurplusDistribution => $this->service->cancel($distribution, $request->validated('reason'), $request->validated('date')));

        return $this->resource($cancelled)->additional(['message' => 'تم إلغاء التوزيع بقيد عكسي.']);
    }

    public function destroy(SurplusDistribution $distribution): JsonResponse
    {
        $this->authorize('delete', $distribution);

        if ($distribution->status !== DistributionStatus::Draft) {
            return response()->json(['message' => 'تُحذف المسودة فقط. التوزيع المعتمد يُلغى بقيد عكسي.'], 422);
        }

        $distribution->delete();

        return response()->json(['message' => 'تم حذف المسودة.']);
    }

    /**
     * ما يستحقه كل مساهم الآن من أرباح لم تُصرف
     */
    public function dividendBalances(SubledgerService $subledger): JsonResponse
    {
        $this->authorize('viewAny', SurplusDistribution::class);

        $trial = $subledger->trialBalance(SubledgerType::MemberDividend);

        return response()->json(['data' => $trial['parties'], 'total' => $trial['total_balance']]);
    }

    public function payDividends(PayDividendsRequest $request): JsonResponse
    {
        $this->authorize('pay', SurplusDistribution::class);

        $data = $request->validated();
        $voucher = $this->accounting(fn (): Voucher => $this->service->payDividends(
            $data,
            array_map('intval', $data['member_ids'] ?? []),
            isset($data['amount']) ? (float) $data['amount'] : null
        ));

        return response()->json([
            'message' => "تم صرف الأرباح بالسند {$voucher->number}.",
            'voucher' => ['id' => $voucher->id, 'number' => $voucher->number, 'amount' => (float) $voucher->amount, 'members_count' => $voucher->details()->count()],
        ], 201);
    }

    protected function resource(SurplusDistribution $distribution): SurplusDistributionResource
    {
        return new SurplusDistributionResource($distribution->load(['fiscalYear', 'policy', 'lines.account', 'members.member']));
    }
}
