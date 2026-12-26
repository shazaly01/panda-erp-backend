<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Projects\Http\Requests\PaySupervisorRequest;
use App\Modules\Projects\Http\Requests\SettleProjectRequest;
use App\Modules\Projects\Http\Resources\ProjectSettlementResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectSettlement;
use App\Modules\Projects\Services\ProjectSettlementService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectSettlementController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function __construct(
        protected ProjectSettlementService $service
    ) {}

    /**
     * ربح المشروع ونصيب مشرفيه المتوقع للسنة، دون حفظ
     */
    public function preview(SettleProjectRequest $request, Project $project): JsonResponse
    {
        $this->authorize('viewAny', ProjectSettlement::class);

        $calculation = $this->service->calculate($project, FiscalYear::findOrFail($request->validated('fiscal_year_id')));
        $calculation['lines'] = array_map(function (array $line): array {
            $party = PartyRegistry::find($line['party_type'], $line['party_id']);

            return [
                ...$line,
                'party_type' => PartyRegistry::keyOf($line['party_type']),
                'name'       => $party ? PartyRegistry::describe($party)['name'] : "#{$line['party_id']}",
            ];
        }, $calculation['lines']);

        return response()->json(['data' => $calculation]);
    }

    public function store(SettleProjectRequest $request, Project $project): JsonResponse
    {
        $this->authorize('create', ProjectSettlement::class);

        $settlement = $this->accounting(fn (): ProjectSettlement => $this->service->settle($project, FiscalYear::findOrFail($request->validated('fiscal_year_id'))));

        return $this->resource($settlement)
            ->additional(['message' => (float) $settlement->supervisors_amount > 0
                ? 'تم إثبات نصيب المشرفين في الحسابات.'
                : 'لا نصيب للمشرفين هذه السنة، ورُحّلت الخسارة للسنة القادمة إن وُجدت.'])
            ->response()
            ->setStatusCode(201);
    }

    public function cancel(Request $request, ProjectSettlement $settlement): ProjectSettlementResource
    {
        $this->authorize('cancel', $settlement);

        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']], ['reason.required' => 'سبب الإلغاء مطلوب.']);
        $cancelled = $this->accounting(fn (): ProjectSettlement => $this->service->cancel($settlement, $data['reason']));

        return $this->resource($cancelled)->additional(['message' => 'تم إلغاء التسوية بقيد عكسي.']);
    }

    /**
     * ما يستحقه كل مشرف الآن من كل المشاريع
     */
    public function balances(SubledgerService $subledger): JsonResponse
    {
        $this->authorize('viewAny', ProjectSettlement::class);

        $trial = $subledger->trialBalance(SubledgerType::ProjectSupervisor);

        return response()->json(['data' => $trial['parties'], 'total' => $trial['total_balance']]);
    }

    public function pay(PaySupervisorRequest $request): JsonResponse
    {
        $this->authorize('pay', ProjectSettlement::class);

        $data = $request->validated();
        $voucher = $this->accounting(fn (): Voucher => $this->service->paySupervisor($data['party_type'], (int) $data['party_id'], $data));

        return response()->json([
            'message' => "تم الصرف بالسند {$voucher->number}.",
            'voucher' => ['id' => $voucher->id, 'number' => $voucher->number, 'amount' => (float) $voucher->amount],
        ], 201);
    }

    protected function resource(ProjectSettlement $settlement): ProjectSettlementResource
    {
        return new ProjectSettlementResource($settlement->load(['project.costCenter', 'fiscalYear', 'lines']));
    }
}
