<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shareholding\Http\Requests\ImportOpeningSharesRequest;
use App\Modules\Shareholding\Http\Requests\PaySubscriptionRequest;
use App\Modules\Shareholding\Http\Requests\QuoteSubscriptionRequest;
use App\Modules\Shareholding\Http\Requests\StoreSubscriptionRequest;
use App\Modules\Shareholding\Http\Resources\ShareSubscriptionResource;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareSubscription;
use App\Modules\Shareholding\Services\ShareSubscriptionService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ShareSubscriptionController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function __construct(
        protected ShareSubscriptionService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ShareSubscription::class);

        $subscriptions = ShareSubscription::query()
            ->with('member')
            ->withSum('movements as shares_completed', 'shares')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = trim((string) $request->input('search'));
                $q->where(fn ($w) => $w
                    ->where('number', 'like', "%{$term}%")
                    ->orWhereHas('member', fn ($m) => $m->where('name', 'like', "%{$term}%")->orWhere('member_number', 'like', "%{$term}%")));
            })
            ->latest('date')
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return ShareSubscriptionResource::collection($subscriptions);
    }

    /**
     * المطلوب وأثر المبلغ المدفوع، دون حفظ
     */
    public function quote(QuoteSubscriptionRequest $request): JsonResponse
    {
        $this->authorize('viewAny', ShareSubscription::class);

        $data = $request->validated();
        $amount = isset($data['amount']) ? (float) $data['amount'] : null;

        return response()->json(['data' => isset($data['subscription_id'])
            ? $this->service->quoteSubscription(ShareSubscription::findOrFail($data['subscription_id']), $amount)
            : $this->service->quote(Member::findOrFail($data['member_id']), $data['date'], (int) $data['shares_count'], $amount)]);
    }

    public function store(StoreSubscriptionRequest $request): JsonResponse
    {
        $this->authorize('create', ShareSubscription::class);

        // قبض الدفعة الأولى يحتاج صلاحية القبض نفسها
        if ($request->filled('payment')) {
            $this->authorize('pay', new ShareSubscription());
        }

        $subscription = $this->accounting(fn (): ShareSubscription => $this->service->create($request->validated()));

        return $this->resource($subscription)
            ->additional(['message' => "تم تسجيل الاشتراك {$subscription->number}."])
            ->response()
            ->setStatusCode(201);
    }

    public function show(ShareSubscription $subscription): ShareSubscriptionResource
    {
        $this->authorize('view', $subscription);

        return $this->resource($subscription);
    }

    public function pay(PaySubscriptionRequest $request, ShareSubscription $subscription): ShareSubscriptionResource
    {
        $this->authorize('pay', $subscription);

        $voucher = $this->accounting(fn (): Voucher => $this->service->pay($subscription, $request->validated()));

        return $this->resource($subscription->refresh())->additional([
            'message' => "تم القبض بالسند {$voucher->number}.",
            'voucher' => ['id' => $voucher->id, 'number' => $voucher->number, 'amount' => (float) $voucher->amount],
        ]);
    }

    public function cancel(ShareSubscription $subscription): ShareSubscriptionResource
    {
        $this->authorize('cancel', $subscription);

        return $this->resource($this->service->cancel($subscription))->additional(['message' => 'تم إلغاء الاشتراك.']);
    }

    /**
     * أسهم ما قبل استخدام النظام، دفعة واحدة
     */
    public function importOpening(ImportOpeningSharesRequest $request): JsonResponse
    {
        $this->authorize('import', Member::class);

        $data = $request->validated();
        $subscriptions = $this->accounting(fn () => $this->service->importOpening($data['members'], $data['as_of'], (int) $data['offset_account_id']));

        return response()->json([
            'message' => "تم إدخال الأسهم. عدد المساهمين: {$subscriptions->count()}.",
            'data'    => [
                'members_count' => $subscriptions->count(),
                'total_paid'    => round((float) $subscriptions->sum('opening_paid'), 2),
            ],
        ], 201);
    }

    protected function resource(ShareSubscription $subscription): ShareSubscriptionResource
    {
        return new ShareSubscriptionResource(
            $subscription->load(['member', 'voucherLines.voucher'])->loadSum('movements as shares_completed', 'shares')
        );
    }
}
