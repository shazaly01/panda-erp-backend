<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Shareholding\Http\Requests\StoreMemberRequest;
use App\Modules\Shareholding\Http\Requests\UpdateMemberRequest;
use App\Modules\Shareholding\Http\Resources\MemberResource;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Services\ShareholdingReportService;
use App\Modules\Shareholding\Services\ShareSubscriptionService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MemberController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Member::class);

        $query = Member::query()
            ->withSum('movements as shares_balance', 'shares')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderBy('name');

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('member_number', 'like', "%{$term}%")
                    ->orWhere('national_id', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%");
            });
        }

        return MemberResource::collection($query->paginate(min(max($request->integer('per_page', 15), 1), 100)));
    }

    public function store(StoreMemberRequest $request, ShareSubscriptionService $service): JsonResponse
    {
        $this->authorize('create', Member::class);

        $member = $this->accounting(fn (): Member => $service->createMember($request->validated()));

        return (new MemberResource($member->refresh()))
            ->additional(['message' => 'تمت إضافة المساهم.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Member $member, ShareholdingReportService $reports): MemberResource
    {
        $this->authorize('view', $member);

        $member->load([
            'employee',
            'partner',
            'subscriptions' => fn ($q) => $q->withSum('movements as shares_completed', 'shares')->latest('date')->latest('id'),
            'movements'     => fn ($q) => $q->orderBy('effective_date')->orderBy('id'),
            'certificates'  => fn ($q) => $q->orderBy('serial_from')->orderBy('id'),
            'requests'      => fn ($q) => $q->with('toMember')->latest('id'),
        ]);

        return (new MemberResource($member))->additional(['summary' => $reports->memberSummary($member)]);
    }

    public function update(UpdateMemberRequest $request, Member $member): MemberResource
    {
        $this->authorize('update', $member);

        $member->update([...$request->validated(), 'updated_by' => $request->user()->id]);

        return (new MemberResource($member->refresh()))->additional(['message' => 'تم تحديث بيانات المساهم.']);
    }

    public function destroy(Member $member): JsonResponse
    {
        $this->authorize('delete', $member);

        if ($member->subscriptions()->exists() || $member->movements()->exists() || $member->requests()->exists()) {
            return response()->json(['message' => 'لا يمكن حذف مساهم له اشتراك أو أسهم أو طلبات. سجّل طلب إنهاء العضوية بدلاً من ذلك.'], 422);
        }

        // فك الربط حتى يمكن ربط الموظف أو العميل بمساهم آخر
        $member->update(['employee_id' => null, 'partner_id' => null]);
        $member->delete();

        return response()->json(['message' => 'تم حذف المساهم.']);
    }
}
