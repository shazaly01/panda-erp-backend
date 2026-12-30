<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Appraisal\AppraisalFilterRequest;
use App\Modules\HR\Http\Requests\Appraisal\SaveAppraisalPolicyRequest;
use App\Modules\HR\Http\Resources\AppraisalPolicyResource;
use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\MonthlyAppraisal;
use App\Modules\HR\Services\AppraisalService;
use App\Modules\HR\Support\AppraisalHierarchy;
use Illuminate\Http\JsonResponse;

/**
 * نتائج التقييم وإقفال الشهر والإعداد. الخدمات تُمرر للدوال لأنها تحتفظ ببيانات الطلب الواحد.
 */
class AppraisalController extends Controller
{
    /**
     * نتائج كل الموظفين في الشهر
     */
    public function index(AppraisalFilterRequest $request, AppraisalService $service): JsonResponse
    {
        $this->authorize('viewAny', MonthlyAppraisal::class);

        $month = $request->month();
        $policy = AppraisalPolicy::current();
        $results = $service->evaluate(
            $service->employeesFor($month, $request->departmentId())->get(),
            $month,
            $policy,
            AppraisalHierarchy::load(),
        )->values();

        return response()->json(['data' => [
            'month'         => $month,
            'is_configured' => $policy->exists,
            'can_close'     => $month < now()->format('Y-m'),
            'departments'   => Department::query()->defaultOrder()->get(['id', 'name']),
            // تفاصيل الأيام والخصومات تُطلب عند فتح الموظف فقط
            'items'         => $results->map(function (array $result): array {
                unset($result['parts']['supervisor']['ratings'], $result['parts']['system']['lines']);

                return $result;
            }),
        ]]);
    }

    public function show(AppraisalFilterRequest $request, Employee $employee, AppraisalService $service): JsonResponse
    {
        $this->authorize('viewAny', MonthlyAppraisal::class);

        $result = $service->evaluate($employee->newCollection([$employee]), $request->month(), AppraisalPolicy::current(), AppraisalHierarchy::load());

        return response()->json(['data' => $result->first()]);
    }

    /**
     * نتائج الموظف المقفلة، للعرض في ملفه
     */
    public function history(Employee $employee): JsonResponse
    {
        $this->authorize('viewAny', MonthlyAppraisal::class);

        $months = MonthlyAppraisal::query()->closed()->where('employee_id', $employee->id)->orderByDesc('month')->limit(24)->get();

        return response()->json(['data' => $months->map(fn (MonthlyAppraisal $appraisal): array => [
            'month'       => $appraisal->month,
            'total'       => $appraisal->total,
            'grade_label' => $appraisal->result['grade_label'],
        ])]);
    }

    public function close(AppraisalFilterRequest $request, AppraisalService $service): JsonResponse
    {
        $this->authorize('manage', MonthlyAppraisal::class);

        $counts = $service->close($request->month(), $request->user()->id);

        return response()->json([
            'message' => match (true) {
                $counts['closed'] === 0 => 'لا توجد نتائج مكتملة لإقفالها.',
                $counts['remaining'] === 0 => "تم إقفال الشهر (العدد: {$counts['closed']}).",
                default => "تم إقفال المكتمل (العدد: {$counts['closed']})، وبقي غير مكتمل: {$counts['remaining']}.",
            },
            'data'    => $counts,
        ]);
    }

    public function reopen(AppraisalFilterRequest $request, Employee $employee, AppraisalService $service): JsonResponse
    {
        $this->authorize('manage', MonthlyAppraisal::class);

        $service->reopen($employee, $request->month(), $request->validated('reason'), $request->user()->id);

        return response()->json(['message' => 'تمت إعادة فتح نتيجة الموظف.']);
    }

    public function policy(): AppraisalPolicyResource
    {
        $this->authorize('manage', MonthlyAppraisal::class);

        return new AppraisalPolicyResource(AppraisalPolicy::current());
    }

    public function updatePolicy(SaveAppraisalPolicyRequest $request): AppraisalPolicyResource
    {
        $this->authorize('manage', MonthlyAppraisal::class);

        $policy = AppraisalPolicy::current();
        $policy->fill($request->validated() + ['updated_by' => $request->user()->id])->save();

        return (new AppraisalPolicyResource($policy))->additional(['message' => 'تم حفظ إعداد التقييم.']);
    }
}
