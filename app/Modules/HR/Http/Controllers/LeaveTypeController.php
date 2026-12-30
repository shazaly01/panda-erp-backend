<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Leave\SaveLeaveTypeRequest;
use App\Modules\HR\Http\Resources\LeaveTypeResource;
use App\Modules\HR\Models\LeaveType;
use App\Modules\HR\Services\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeaveTypeController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $balances)
    {
        $this->authorizeResource(LeaveType::class, 'leave_type');
    }

    public function index(): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection(LeaveType::query()->withCount('requests')->orderBy('id')->get());
    }

    public function store(SaveLeaveTypeRequest $request): LeaveTypeResource
    {
        return new LeaveTypeResource(LeaveType::create([
            ...$this->attributes($request),
            // عمود داخلي مطلوب في الجدول ولا يراه المستخدم
            'code' => (string) Str::ulid(),
        ]));
    }

    public function show(LeaveType $leaveType): LeaveTypeResource
    {
        return new LeaveTypeResource($leaveType->loadCount('requests'));
    }

    public function update(SaveLeaveTypeRequest $request, LeaveType $leaveType): LeaveTypeResource|JsonResponse
    {
        if (
            $request->boolean('is_paid') !== $leaveType->is_paid
            && $leaveType->requests()->whereIn('status', ['pending', 'approved'])->exists()
        ) {
            return response()->json([
                'message' => 'لا يتغير «براتب» أو «بدون راتب» بعد استخدام النوع، لأنه يغيّر رواتب سابقة. أضف نوعاً جديداً.',
            ], 422);
        }

        DB::transaction(function () use ($request, $leaveType): void {
            $previousDays = (float) $leaveType->max_days_per_year;
            $leaveType->update($this->attributes($request));
            $this->balances->followTypeDays($leaveType, $previousDays);
        });

        return new LeaveTypeResource($leaveType);
    }

    public function destroy(LeaveType $leaveType): JsonResponse
    {
        if ($leaveType->requests()->exists()) {
            return response()->json(['message' => 'لا يُحذف هذا النوع لأن عليه طلبات إجازة.'], 422);
        }

        $leaveType->delete();

        return response()->json(['message' => 'تم حذف نوع الإجازة.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(SaveLeaveTypeRequest $request): array
    {
        $data = $request->validated();

        return [...$data, 'max_days_per_year' => $data['max_days_per_year'] ?? 0];
    }
}
