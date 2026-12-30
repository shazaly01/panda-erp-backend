<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Enums\AppraisalGrade;
use App\Modules\HR\Http\Requests\Appraisal\AppraisalFilterRequest;
use App\Modules\HR\Http\Requests\Appraisal\SaveDailyRatingsRequest;
use App\Modules\HR\Http\Requests\Appraisal\SaveMonthlyRatingsRequest;
use App\Modules\HR\Http\Resources\AppraisalPolicyResource;
use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\MonthlyAppraisal;
use App\Modules\HR\Services\TeamRatingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * تقييم الفريق: اليومي والشهري. الخدمات تُمرر للدوال لأنها تحتفظ ببيانات الطلب الواحد.
 */
class TeamRatingController extends Controller
{
    /**
     * ما تحتاجه الشاشة قبل تحميل الفريق: التبويبات والتقديرات والإعداد
     */
    public function context(Request $request, TeamRatingService $service): JsonResponse
    {
        $this->authorize('rate', MonthlyAppraisal::class);

        $policy = AppraisalPolicy::current();
        $canManage = $request->user()->can('manage', MonthlyAppraisal::class);

        return response()->json(['data' => [
            'policy'      => new AppraisalPolicyResource($policy),
            'grades'      => AppraisalGrade::options(),
            'tabs'        => $service->tabs($request->user(), $policy),
            'can_manage'  => $canManage,
            // القسم يختاره من يقيّم نيابة عن المشرفين فقط
            'departments' => $canManage ? Department::query()->defaultOrder()->get(['id', 'name']) : [],
        ]]);
    }

    public function day(AppraisalFilterRequest $request, TeamRatingService $service): JsonResponse
    {
        $this->authorizeTeam($request);

        return response()->json(['data' => $service->day($request->user(), $request->day(), $request->departmentId())]);
    }

    public function saveDay(SaveDailyRatingsRequest $request, TeamRatingService $service): JsonResponse
    {
        $this->authorize('rate', MonthlyAppraisal::class);

        $count = $service->saveDay($request->user(), $request->validated('date'), $request->validated('ratings'));

        return response()->json(['message' => "تم حفظ التقييم (العدد: {$count})."]);
    }

    public function month(AppraisalFilterRequest $request, TeamRatingService $service): JsonResponse
    {
        $this->authorizeTeam($request);

        return response()->json(['data' => $service->month($request->user(), $request->month(), $request->departmentId())]);
    }

    public function saveMonth(SaveMonthlyRatingsRequest $request, TeamRatingService $service): JsonResponse
    {
        $this->authorize('rate', MonthlyAppraisal::class);

        $count = $service->saveMonth($request->user(), $request->validated('month'), $request->validated('ratings'));

        return response()->json(['message' => "تم حفظ التقييم (العدد: {$count})."]);
    }

    private function authorizeTeam(AppraisalFilterRequest $request): void
    {
        $this->authorize($request->departmentId() === null ? 'rate' : 'manage', MonthlyAppraisal::class);
    }
}
