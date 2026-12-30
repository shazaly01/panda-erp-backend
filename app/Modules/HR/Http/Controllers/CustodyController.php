<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Custody\AdjustCustodyQuantityRequest;
use App\Modules\HR\Http\Requests\Custody\AssignCustodyRequest;
use App\Modules\HR\Http\Requests\Custody\AssignCustodyToManyRequest;
use App\Modules\HR\Http\Requests\Custody\AssignEmployeeCustodiesRequest;
use App\Modules\HR\Http\Requests\Custody\CreateCustodyFromIssueRequest;
use App\Modules\HR\Http\Requests\Custody\CustodyLifecycleActionRequest;
use App\Modules\HR\Http\Requests\Custody\ReceiveEmployeeCustodiesRequest;
use App\Modules\HR\Http\Requests\Custody\ReturnCustodyRequest;
use App\Modules\HR\Http\Requests\Custody\StoreCustodyRequest;
use App\Modules\HR\Http\Requests\Custody\TransferCustodyRequest;
use App\Modules\HR\Http\Requests\Custody\UpdateCustodyRequest;
use App\Modules\HR\Http\Resources\CustodyHoldingResource;
use App\Modules\HR\Http\Resources\CustodyLogResource;
use App\Modules\HR\Http\Resources\CustodyResource;
use App\Modules\HR\Models\Custody;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\CustodyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use RuntimeException;

class CustodyController extends Controller
{
    public function __construct(
        protected readonly CustodyService $custodyService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Custody::class);

        $perPage = (int) $request->input('per_page', 15);
        $custodies = $this->custodyService->paginate(
            $request->only([
                'search',
                'similar_name',
                'status',
                'condition',
                'category_id',
                'employee_id',
                'source_type',
                'warehouse_id',
                'purchase_issue_id',
            ]),
            $perPage
        );

        return CustodyResource::collection($custodies);
    }

    public function summary(): JsonResponse
    {
        $this->authorize('viewAny', Custody::class);

        return response()->json([
            'data' => $this->custodyService->getSummary(),
        ]);
    }

    public function store(StoreCustodyRequest $request): JsonResponse
    {
        $this->authorize('create', Custody::class);

        try {
            $validated = $request->validated();

            if (! empty($validated['serial_numbers'])) {
                $custodies = $this->custodyService->createWithSerials(
                    $validated,
                    $validated['serial_numbers'],
                    (int) $request->user()->id
                );

                return response()->json([
                    'message' => "تم إضافة ({$custodies->count()}) عهدة بأرقامها التسلسلية بنجاح.",
                    'data' => CustodyResource::collection($custodies),
                ], 201);
            }

            $custody = $this->custodyService->create($validated, (int) $request->user()->id);

            return response()->json([
                'message' => ! empty($validated['employee_id'])
                    ? 'تم إضافة العهدة وتسليمها للموظف بنجاح.'
                    : 'تم إضافة العهدة إلى المخزن بنجاح.',
                'data' => new CustodyResource($custody),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function show(Custody $custody): JsonResponse
    {
        $this->authorize('view', $custody);

        return response()->json([
            'data' => new CustodyResource($this->custodyService->find((int) $custody->id)),
        ]);
    }

    public function update(UpdateCustodyRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('update', $custody);

        try {
            $updated = $this->custodyService->update(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تحديث بيانات العهدة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Custody $custody): JsonResponse
    {
        $this->authorize('delete', $custody);

        try {
            $this->custodyService->delete($custody);

            return response()->json([
                'message' => 'تم حذف العهدة بنجاح.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function adjustQuantity(AdjustCustodyQuantityRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('update', $custody);

        try {
            $validated = $request->validated();
            $userId = (int) $request->user()->id;
            $updated = $validated['mode'] === 'add'
                ? $this->custodyService->addQuantity($custody, $validated, $userId)
                : $this->custodyService->correctQuantity($custody, $validated, $userId);

            return response()->json([
                'message' => $validated['mode'] === 'add'
                    ? 'تمت زيادة الكمية في المخزن بنجاح.'
                    : 'تم تصحيح الكمية بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function assign(AssignCustodyRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $validated = $request->validated();
            $updated = $this->custodyService->assign(
                $custody,
                (int) $validated['employee_id'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تسليم العهدة للموظف بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function assignToMany(AssignCustodyToManyRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $validated = $request->validated();
            $updated = $this->custodyService->assignToMany(
                $custody,
                $validated['lines'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => count($validated['lines']) === 1
                    ? 'تم تسليم العهدة للموظف بنجاح.'
                    : 'تم تسليم العهدة لعدد (' . count($validated['lines']) . ') موظفين بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function receive(ReceiveEmployeeCustodiesRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $validated = $request->validated();
            $updated = $this->custodyService->receiveCustody(
                $custody,
                $validated['lines'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم استلام العهدة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function returnFromEmployee(ReturnCustodyRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $validated = $request->validated();
            $updated = $this->custodyService->returnFromEmployee(
                $custody,
                $validated,
                (int) $request->user()->id
            );

            $msg = ! empty($validated['return_to_warehouse'])
                ? 'تم إرجاع العهدة إلى المخزن بنجاح.'
                : 'تم استلام العهدة من الموظف بنجاح.';

            return response()->json([
                'message' => $msg,
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function transfer(TransferCustodyRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $validated = $request->validated();
            $updated = $this->custodyService->transfer(
                $custody,
                (int) $validated['to_employee_id'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم نقل العهدة إلى الموظف الجديد بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function sendToMaintenance(CustodyLifecycleActionRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $updated = $this->custodyService->sendToMaintenance(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم إرسال العهدة إلى الصيانة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function returnFromMaintenance(CustodyLifecycleActionRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $updated = $this->custodyService->returnFromMaintenance(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم استلام العهدة من الصيانة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function markAsDamaged(CustodyLifecycleActionRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $updated = $this->custodyService->markAsDamaged(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تسجيل تلف العهدة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function markAsLost(CustodyLifecycleActionRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $updated = $this->custodyService->markAsLost(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تسجيل فقدان العهدة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function retire(CustodyLifecycleActionRequest $request, Custody $custody): JsonResponse
    {
        $this->authorize('manage', $custody);

        try {
            $updated = $this->custodyService->retire(
                $custody,
                $request->validated(),
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تكهين واستبعاد العهدة بنجاح.',
                'data' => new CustodyResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function createFromPurchaseIssue(CreateCustodyFromIssueRequest $request): JsonResponse
    {
        $this->authorize('create', Custody::class);

        try {
            $validated = $request->validated();
            $custodies = $this->custodyService->createFromPurchaseIssue(
                (int) $validated['purchase_issue_id'],
                ! empty($validated['employee_id']) ? (int) $validated['employee_id'] : null,
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => "تم تسجيل عدد ({$custodies->sum('quantity')}) قطعة عهدة من إذن الصرف بنجاح.",
                'data' => CustodyResource::collection($custodies),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function employeeClearance(Request $request, int $employeeId): JsonResponse
    {
        $this->authorize('viewAny', Custody::class);

        $data = $this->clearanceData($employeeId);

        if ($request->boolean('with_history')) {
            $data['settlements'] = CustodyLogResource::collection($this->custodyService->getEmployeeSettlements($employeeId));
        }

        return response()->json(['data' => $data]);
    }

    public function assignToEmployee(AssignEmployeeCustodiesRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('manage', Custody::class);

        try {
            $validated = $request->validated();
            $this->custodyService->assignManyToEmployee(
                (int) $employee->id,
                $validated['lines'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم تسليم العهد للموظف بنجاح.',
                'data' => $this->clearanceData((int) $employee->id),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function receiveFromEmployee(ReceiveEmployeeCustodiesRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('manage', Custody::class);

        try {
            $validated = $request->validated();
            $this->custodyService->receiveFromEmployee(
                (int) $employee->id,
                $validated['lines'],
                $validated,
                (int) $request->user()->id
            );

            return response()->json([
                'message' => 'تم استلام العهد من الموظف بنجاح.',
                'data' => $this->clearanceData((int) $employee->id),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function clearanceData(int $employeeId): array
    {
        $clearance = $this->custodyService->getEmployeeClearanceStatus($employeeId);

        return [
            'employee_id' => $clearance['employee_id'],
            'is_clear' => $clearance['is_clear'],
            'active_custodies_count' => $clearance['active_custodies_count'],
            'total_estimated_value' => $clearance['total_estimated_value'],
            'custodies' => CustodyResource::collection($clearance['custodies']),
            'holdings' => CustodyHoldingResource::collection($clearance['holdings']),
        ];
    }
}
