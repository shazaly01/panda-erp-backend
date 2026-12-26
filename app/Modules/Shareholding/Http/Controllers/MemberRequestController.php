<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shareholding\Http\Requests\ApproveMembershipRequest;
use App\Modules\Shareholding\Http\Requests\PayRedemptionRequest;
use App\Modules\Shareholding\Http\Requests\RejectMembershipRequest;
use App\Modules\Shareholding\Http\Requests\SettleMembershipRequest;
use App\Modules\Shareholding\Http\Requests\StoreMembershipRequest;
use App\Modules\Shareholding\Http\Resources\MemberRequestResource;
use App\Modules\Shareholding\Models\MemberRequest;
use App\Modules\Shareholding\Services\MemberRequestService;
use App\Modules\Shareholding\Services\ShareholdingReportService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MemberRequestController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function __construct(
        protected MemberRequestService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', MemberRequest::class);

        $requests = MemberRequest::query()
            ->with(['member', 'toMember'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->latest('request_date')
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return MemberRequestResource::collection($requests);
    }

    public function store(StoreMembershipRequest $request): JsonResponse
    {
        $this->authorize('create', MemberRequest::class);

        $memberRequest = $this->accounting(fn (): MemberRequest => $this->service->create($request->validated()));

        return $this->resource($memberRequest)
            ->additional(['message' => "تم تسجيل الطلب {$memberRequest->number}."])
            ->response()
            ->setStatusCode(201);
    }

    public function show(MemberRequest $memberRequest, ShareholdingReportService $reports): MemberRequestResource
    {
        $this->authorize('view', $memberRequest);

        // ما يحتاجه المجلس لاتخاذ القرار: أسهم العضو وما دفعه وما عليه
        return $this->resource($memberRequest)->additional(['member_summary' => $reports->memberSummary($memberRequest->member)]);
    }

    public function approve(ApproveMembershipRequest $request, MemberRequest $memberRequest): MemberRequestResource
    {
        $this->authorize('decide', $memberRequest);

        $approved = $this->accounting(fn (): MemberRequest => $this->service->approve($memberRequest, $this->decision($request->validated())));

        return $this->resource($approved)->additional(['message' => 'تم اعتماد الطلب وتنفيذه.']);
    }

    public function settle(SettleMembershipRequest $request, MemberRequest $memberRequest): MemberRequestResource
    {
        $this->authorize('decide', $memberRequest);

        $settled = $this->accounting(fn (): MemberRequest => $this->service->settle($memberRequest, $this->decision($request->validated())));

        return $this->resource($settled)->additional(['message' => 'تمت تسوية أسهم العضو.']);
    }

    public function reject(RejectMembershipRequest $request, MemberRequest $memberRequest): MemberRequestResource
    {
        $this->authorize('decide', $memberRequest);

        return $this->resource($this->service->reject($memberRequest, $request->validated()))->additional(['message' => 'تم رفض الطلب.']);
    }

    public function cancel(MemberRequest $memberRequest): MemberRequestResource
    {
        $this->authorize('cancel', $memberRequest);

        return $this->resource($this->service->cancel($memberRequest))->additional(['message' => 'تم إلغاء الطلب.']);
    }

    public function pay(PayRedemptionRequest $request, MemberRequest $memberRequest): MemberRequestResource
    {
        $this->authorize('pay', $memberRequest);

        $voucher = $this->accounting(fn (): Voucher => $this->service->payRedemption($memberRequest, $request->validated()));

        return $this->resource($memberRequest)->additional([
            'message' => "تم الصرف بالسند {$voucher->number}.",
            'voucher' => ['id' => $voucher->id, 'number' => $voucher->number, 'amount' => (float) $voucher->amount],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function decision(array $data): array
    {
        if (isset($data['settlement_amount'])) {
            $data['settlement_amount'] = (float) $data['settlement_amount'];
        }

        return $data;
    }

    protected function resource(MemberRequest $memberRequest): MemberRequestResource
    {
        return new MemberRequestResource($memberRequest->load(['member', 'toMember']));
    }
}
