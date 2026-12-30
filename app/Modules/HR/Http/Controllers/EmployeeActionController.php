<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\ExitReason;
use App\Modules\HR\Http\Requests\EmployeeAction\CloseEmployeeActionRequest;
use App\Modules\HR\Http\Requests\EmployeeAction\EmployeeActionFilterRequest;
use App\Modules\HR\Http\Requests\EmployeeAction\SaveEmployeeActionRequest;
use App\Modules\HR\Http\Resources\EmployeeActionResource;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Services\EmployeeActionContextService;
use App\Modules\HR\Services\EmployeeActionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * الإجراءات الوظيفية: النقل والترقية وإنهاء الخدمة والعودة إليها
 */
class EmployeeActionController extends Controller
{
    public function __construct(
        private readonly EmployeeActionService $service
    ) {}

    public function index(EmployeeActionFilterRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', EmployeeAction::class);

        $filters = $request->validated();

        $actions = EmployeeAction::query()
            ->with(EmployeeActionResource::RELATIONS)
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($match) => $match
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('employee', fn ($employee) => $employee->where(fn ($name) => $name
                    ->where('full_name', 'like', "%{$search}%")
                    ->orWhere('employee_number', 'like', "%{$search}%")))))
            ->latest('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return EmployeeActionResource::collection($actions);
    }

    public function show(EmployeeAction $employeeAction): EmployeeActionResource
    {
        $this->authorize('view', $employeeAction);

        return $this->resource($employeeAction);
    }

    /**
     * وضع الموظف الحالي وما يرتبط به، لشاشة تسجيل القرار
     */
    public function context(Request $request, Employee $employee, EmployeeActionContextService $context): JsonResponse
    {
        $this->authorize('create', EmployeeAction::class);

        return response()->json(['data' => $context->for($employee, $request->user()) + ['exit_reasons' => ExitReason::options()]]);
    }

    /**
     * المسيرة الوظيفية للموظف: كل قراراته من الأحدث
     */
    public function history(Employee $employee): AnonymousResourceCollection
    {
        $this->authorize('viewAny', EmployeeAction::class);

        return EmployeeActionResource::collection(
            $employee->actions()->with(EmployeeActionResource::RELATIONS)->latest('effective_date')->latest('id')->get()
        );
    }

    public function store(SaveEmployeeActionRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('create', EmployeeAction::class);

        $approve = $request->boolean('approve');

        if ($approve) {
            $this->authorize('approve', EmployeeAction::class);
        }

        $action = $this->service->submit($employee, $request->validated(), $request->user(), $approve);

        return $this->resource($action)
            ->additional(['message' => $this->message($action)])
            ->response()
            ->setStatusCode(201);
    }

    public function approve(Request $request, EmployeeAction $employeeAction): EmployeeActionResource
    {
        $this->authorize('approve', EmployeeAction::class);

        $action = $this->service->approve($employeeAction, $request->user());

        return $this->resource($action)->additional(['message' => $this->message($action)]);
    }

    public function reject(CloseEmployeeActionRequest $request, EmployeeAction $employeeAction): EmployeeActionResource
    {
        $this->authorize('approve', EmployeeAction::class);

        $action = $this->service->reject($employeeAction, $request->user(), $request->validated('reason'));

        return $this->resource($action)->additional(['message' => 'تم رفض القرار.']);
    }

    public function execute(EmployeeAction $employeeAction): EmployeeActionResource
    {
        $this->authorize('approve', EmployeeAction::class);

        $action = $this->service->execute($employeeAction);

        return $this->resource($action)->additional(['message' => $this->message($action)]);
    }

    public function cancel(CloseEmployeeActionRequest $request, EmployeeAction $employeeAction): EmployeeActionResource
    {
        $this->authorize('cancel', $employeeAction);

        $action = $this->service->cancel($employeeAction, $request->user(), $request->validated('reason'));

        return $this->resource($action)->additional(['message' => 'أُلغي القرار وعاد وضع الموظف كما كان قبله.']);
    }

    private function resource(EmployeeAction $action): EmployeeActionResource
    {
        return new EmployeeActionResource($action->load(EmployeeActionResource::RELATIONS));
    }

    private function message(EmployeeAction $action): string
    {
        return match (true) {
            $action->status === EmployeeActionStatus::Pending  => 'تم تسجيل القرار، وينتظر الاعتماد.',
            $action->status === EmployeeActionStatus::Executed => 'تم تنفيذ القرار.',
            $action->execution_error !== null                  => "اعتُمد القرار ولم يُنفذ بعد: {$action->execution_error}",
            default                                            => "اعتُمد القرار، وينفذ تلقائياً في {$action->execute_on->toDateString()}.",
        };
    }
}
