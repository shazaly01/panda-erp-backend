<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Models\Partner;
use App\Modules\Loyalty\Http\Requests\EnrollMemberRequest;
use App\Modules\Loyalty\Http\Requests\MemberActionRequest;
use App\Modules\Loyalty\Http\Resources\MemberResource;
use App\Modules\Loyalty\Http\Resources\PointMovementResource;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\SegmentTransfer;
use App\Modules\Loyalty\Services\MemberPresenter;
use App\Modules\Loyalty\Services\MemberService;
use App\Modules\Loyalty\Services\PointsLedger;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MemberController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected MemberService $service,
        protected MemberPresenter $presenter
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Member::class);

        $search = trim((string) $request->input('search'));

        $members = Member::query()
            ->with(['partner', 'segment', 'level'])
            ->withSum('movements', 'points')
            ->when($search !== '', function ($query) use ($search): void {
                $phone = ltrim(preg_replace('/\D+/', '', $search) ?? '', '0');

                $query->where(function ($q) use ($search, $phone): void {
                    $q->where('member_number', 'like', "%{$search}%")
                        ->orWhereHas('partner', fn ($p) => $p->where('name', 'like', "%{$search}%"))
                        ->when($phone !== '', fn ($p) => $p->orWhere('phone', 'like', "%{$phone}%"));
                });
            })
            ->when($request->filled('segment_id'), fn ($q) => $q->where('segment_id', $request->integer('segment_id')))
            ->when($request->filled('level_id'), fn ($q) => $q->where('level_id', $request->integer('level_id')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('is_potential'), fn ($q) => $request->boolean('is_potential') ? $q->whereNull('first_purchase_at') : $q->whereNotNull('first_purchase_at'))
            ->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 15))));

        return MemberResource::collection($members);
    }

    public function show(Member $member): JsonResponse
    {
        $this->authorize('view', $member);

        $transfers = $member->transfers()->with(['fromSegment', 'toSegment', 'creator'])->latest('id')->get();

        return response()->json(['data' => [
            ...$this->presenter->card($member),
            'transfers' => $transfers->map(fn (SegmentTransfer $transfer): array => [
                'id'         => $transfer->id,
                'from'       => $transfer->fromSegment?->name,
                'to'         => $transfer->toSegment?->name,
                'reason'     => $transfer->reason,
                'created_by' => $transfer->creator?->full_name ?? $transfer->creator?->username,
                'created_at' => $transfer->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /**
     * بحث الكاشير بالهاتف أو بالعميل المختار: العضو وبطاقته، أو العملاء المسجلون بالهاتف ليضمهم
     */
    public function lookup(Request $request): JsonResponse
    {
        $this->authorize('serve', Member::class);

        $data = $request->validate([
            'phone'      => ['required_without:partner_id', 'nullable', 'string', 'max:30'],
            'partner_id' => ['nullable', 'integer'],
        ]);

        $member = ! empty($data['partner_id'])
            ? $this->service->activeForPartner((int) $data['partner_id'])
            : $this->service->findByPhone($data['phone']);

        $phone = $this->service->normalizePhone($data['phone'] ?? null);

        return response()->json(['data' => [
            'member'   => $member !== null ? $this->presenter->card($member) : null,
            'partners' => $member !== null ? [] : $this->service->partnersWithPhone($phone)
                ->map(fn (Partner $partner): array => ['id' => $partner->id, 'name' => $partner->name, 'phone' => $partner->phone])
                ->all(),
        ]]);
    }

    public function store(EnrollMemberRequest $request): JsonResponse
    {
        $this->authorize('create', Member::class);

        $member = $this->service->quickEnroll($request->validated(), $request->user()->id);

        return response()->json(['message' => 'تمت إضافة العضو.', 'data' => $this->presenter->card($member)], 201);
    }

    public function bulk(MemberActionRequest $request): JsonResponse
    {
        $this->authorize('create', Member::class);

        $result = $this->service->bulkEnroll($request->validated('partner_ids'), (int) $request->validated('segment_id'), $request->user()->id);

        return response()->json(['message' => "أُضيف {$result['enrolled']} عضواً.", 'data' => $result]);
    }

    public function update(MemberActionRequest $request, Member $member): JsonResponse
    {
        $this->authorize('update', $member);

        $member->update(['is_active' => $request->boolean('is_active'), 'updated_by' => $request->user()->id]);

        return response()->json([
            'message' => $member->is_active ? 'تم تفعيل العضوية.' : 'تم إيقاف العضوية، ونقاطها محفوظة.',
            'data'    => $this->presenter->card($member),
        ]);
    }

    public function transfer(MemberActionRequest $request, Member $member): JsonResponse
    {
        $this->authorize('transfer', $member);

        $member = $this->service->transfer($member, (int) $request->validated('segment_id'), $request->validated('reason'), $request->user()->id);

        return response()->json(['message' => 'تم نقل العضو.', 'data' => $this->presenter->card($member)]);
    }

    public function points(Request $request, Member $member): AnonymousResourceCollection
    {
        $this->authorize('view', $member);

        return PointMovementResource::collection(
            $member->movements()
                ->with(['salesInvoice', 'creator'])
                ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
                ->latest('id')
                ->paginate(min(100, max(1, $request->integer('per_page', 15))))
        );
    }

    public function adjust(MemberActionRequest $request, Member $member, PointsLedger $ledger): JsonResponse
    {
        $this->authorize('adjustPoints', $member);

        $ledger->adjust($member, (float) $request->validated('points'), $request->validated('reason'), $request->user()->id);

        return response()->json(['message' => 'تم تسجيل التسوية.', 'data' => $this->presenter->card($member)]);
    }
}
