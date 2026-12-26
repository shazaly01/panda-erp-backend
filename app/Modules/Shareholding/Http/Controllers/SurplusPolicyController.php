<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Controllers\Concerns\ReportsAccountingErrors;
use App\Modules\Shareholding\Http\Requests\StoreSurplusPolicyRequest;
use App\Modules\Shareholding\Http\Resources\SurplusPolicyResource;
use App\Modules\Shareholding\Models\SurplusPolicy;
use App\Modules\Shareholding\Services\SurplusPolicyService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * كل قرار توزيع سياسة مستقلة بتاريخ سريانها، ولا تُعدَّل بعد تسجيلها
 */
class SurplusPolicyController extends Controller
{
    use AuthorizesRequests, ReportsAccountingErrors;

    public function __construct(
        protected SurplusPolicyService $service
    ) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SurplusPolicy::class);

        return SurplusPolicyResource::collection(
            SurplusPolicy::query()->with('lines.account')->withCount('distributions')->orderByDesc('effective_from')->orderByDesc('id')->get()
        );
    }

    public function templates(): JsonResponse
    {
        $this->authorize('viewAny', SurplusPolicy::class);

        return response()->json(['data' => $this->service->templates()]);
    }

    public function store(StoreSurplusPolicyRequest $request): JsonResponse
    {
        $this->authorize('create', SurplusPolicy::class);

        $policy = $this->accounting(fn (): SurplusPolicy => $this->service->create($request->validated()));

        return (new SurplusPolicyResource($policy))
            ->additional(['message' => 'تم تسجيل سياسة التوزيع.'])
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(SurplusPolicy $policy): JsonResponse
    {
        $this->authorize('delete', $policy);

        if ($policy->distributions()->withTrashed()->exists()) {
            return response()->json(['message' => 'لا يمكن حذف سياسة استُخدمت في توزيع. سجّل سياسة جديدة بتاريخ سريانها.'], 422);
        }

        $policy->delete();

        return response()->json(['message' => 'تم حذف السياسة.']);
    }
}
