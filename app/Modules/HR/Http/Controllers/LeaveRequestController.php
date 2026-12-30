<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Leave\LeaveReasonRequest;
use App\Modules\HR\Http\Requests\Leave\ReturnFromLeaveRequest;
use App\Modules\HR\Http\Requests\Leave\StoreLeaveRequest;
use App\Modules\HR\Http\Requests\Leave\UpdateLeaveRequest;
use App\Modules\HR\Http\Resources\LeaveRequestResource;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Services\LeaveService;
use App\Modules\HR\Support\RequestedEmployee;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

class LeaveRequestController extends Controller
{
    public function __construct(private readonly LeaveService $leaveService)
    {
        /**
         * تفعيل السياسة (LeaveRequestPolicy)
         * لاحظ أن اسم المتغير في الراوت يجب أن يكون leave_request
         */
        $this->authorizeResource(LeaveRequest::class, 'leave_request');
    }

    /**
     * عرض قائمة الإجازات
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        // تم الفحص تلقائياً عبر LeaveRequestPolicy@viewAny

        $user = Auth::user();
        $query = LeaveRequest::with(['employee', 'leaveType', 'approver']);

        // منطق الخدمة الذاتية (ESS)
        // إذا لم يكن لديه صلاحية إدارة أو عرض الإجازات العامة، يرى طلباته فقط (ولا شيء إن لم يُربط حسابه بموظف)
        if ($user->cannot('viewAll', LeaveRequest::class)) {
            $query->where('employee_id', $user->employee_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('leave_type_id')) {
            $query->where('leave_type_id', $request->integer('leave_type_id'));
        }

        $search = trim((string) $request->input('search'));
        if ($search !== '') {
            $query->whereHas('employee', fn ($employee) => $employee->where(fn ($q) => $q
                ->where('full_name', 'like', "%{$search}%")
                ->orWhere('employee_number', 'like', "%{$search}%")));
        }

        return LeaveRequestResource::collection($query->latest()->paginate(15));
    }

    /**
     * إنشاء طلب إجازة: من يدير الإجازات يختار الموظف، وغيره يطلب لنفسه
     */
    public function store(StoreLeaveRequest $request): LeaveRequestResource
    {
        // تم الفحص تلقائياً عبر LeaveRequestPolicy@create

        $data = $request->validated();
        $user = $request->user();
        $employee = RequestedEmployee::resolve($user, $data['employee_id'] ?? null, $user->can('hr.leaves.manage'));
        unset($data['employee_id']);

        return $this->resource($this->leaveService->submit($employee, $data));
    }

    /**
     * عرض طلب إجازة محدد
     */
    public function show(LeaveRequest $leaveRequest): LeaveRequestResource
    {
        // تم الفحص تلقائياً عبر LeaveRequestPolicy@view
        return $this->resource($leaveRequest);
    }

    /**
     * تعديل طلب الإجازة وهو معلق
     */
    public function update(UpdateLeaveRequest $request, LeaveRequest $leaveRequest): LeaveRequestResource
    {
        // تم الفحص تلقائياً عبر LeaveRequestPolicy@update
        return $this->resource($this->leaveService->update($leaveRequest, $request->validated()));
    }

    /**
     * سحب الطلب وهو معلق
     */
    public function destroy(LeaveRequest $leaveRequest): JsonResponse
    {
        // تم الفحص تلقائياً عبر LeaveRequestPolicy@delete
        $this->leaveService->withdraw($leaveRequest);

        return response()->json(['message' => 'تم إلغاء طلب الإجازة بنجاح.'], 200);
    }

    /**
     * ما يراه المعتمد قبل قراره: الرصيد والغياب والزملاء والراتب المرحّل
     */
    public function review(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('approve', $leaveRequest);

        return response()->json(['data' => $this->leaveService->review($leaveRequest, $request->user())]);
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('approve', $leaveRequest);

        return $this->decided('تم اعتماد الإجازة.', $this->leaveService->approve(
            $leaveRequest,
            $request->user(),
            $request->boolean('confirm_payroll'),
        ));
    }

    public function reject(LeaveReasonRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('approve', $leaveRequest);

        return $this->decided('تم رفض طلب الإجازة.', $this->leaveService->reject(
            $leaveRequest,
            $request->user(),
            $request->validated('reason'),
        ));
    }

    public function cancel(LeaveReasonRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('approve', $leaveRequest);

        return $this->decided('تم إلغاء الإجازة وإعادة أيامها إلى الرصيد.', $this->leaveService->cancel(
            $leaveRequest,
            $request->user(),
            $request->validated('reason'),
            $request->boolean('confirm_payroll'),
        ));
    }

    public function returnEarly(ReturnFromLeaveRequest $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('approve', $leaveRequest);

        return $this->decided('تم تسجيل العودة وإعادة الأيام الباقية إلى الرصيد.', $this->leaveService->returnEarly(
            $leaveRequest,
            $request->user(),
            Carbon::parse($request->validated('last_day'))->startOfDay(),
            $request->boolean('confirm_payroll'),
        ));
    }

    private function decided(string $message, LeaveRequest $leaveRequest): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $this->resource($leaveRequest)]);
    }

    private function resource(LeaveRequest $leaveRequest): LeaveRequestResource
    {
        return new LeaveRequestResource($leaveRequest->load(['employee', 'leaveType', 'approver']));
    }
}
