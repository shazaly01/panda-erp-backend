<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Core\Services\SequenceService;
use App\Modules\HR\Enums\CustodyCondition;
use App\Modules\HR\Enums\CustodyLogAction;
use App\Modules\HR\Enums\CustodySourceType;
use App\Modules\HR\Enums\CustodyStatus;
use App\Modules\HR\Models\Custody;
use App\Modules\HR\Models\CustodyLog;
use App\Modules\HR\Models\Employee;
use App\Modules\Inventory\Enums\StockSerialStatus;
use App\Modules\Inventory\Models\StockSerial;
use App\Modules\Inventory\Services\StockMovementService;
use App\Modules\Purchasing\Enums\IssueStatus;
use App\Modules\Purchasing\Models\PurchaseIssue;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class CustodyService
{
    public function __construct(
        protected readonly SequenceService $sequenceService,
        protected readonly StockMovementService $stockMovementService
    ) {}

    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Custody::query()
            ->with([
                'category',
                'employee.department',
                'employee.position',
                'warehouse',
                'product',
                'purchaseIssue',
            ])
            ->withCount(['logs', 'documents']);

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('code', 'like', "%{$search}%")
                    ->orWhere('item_name', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['condition'])) {
            $query->where('condition', (string) $filters['condition']);
        }

        if (! empty($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if (! empty($filters['source_type'])) {
            $query->where('source_type', (string) $filters['source_type']);
        }

        if (! empty($filters['warehouse_id'])) {
            $query->where('warehouse_id', (int) $filters['warehouse_id']);
        }

        if (! empty($filters['purchase_issue_id'])) {
            $query->where('purchase_issue_id', (int) $filters['purchase_issue_id']);
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    public function find(int $id): Custody
    {
        return Custody::with([
            'category',
            'employee.department',
            'employee.position',
            'warehouse',
            'product',
            'productUnit.unit',
            'stockSerial',
            'purchaseIssue',
            'documents',
            'logs.fromEmployee',
            'logs.toEmployee',
            'logs.warehouse',
            'logs.performer',
            'logs.documents',
            'creator',
            'updater',
        ])->findOrFail($id);
    }

    /**
     * إنشاء عهدة جديدة (يدعم الإضافة والتسليم المباشر لموظف في خطوة واحدة)
     */
    public function create(array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($data, $userId): Custody {
            $employeeId = ! empty($data['employee_id']) ? (int) $data['employee_id'] : null;
            $actionDate = ! empty($data['received_date'])
                ? Carbon::parse($data['received_date'])->toDateString()
                : Carbon::today()->toDateString();

            $condition = $data['condition'] ?? CustodyCondition::Good->value;
            $code = ! empty($data['code'])
                ? (string) $data['code']
                : $this->generateCustodyCode($actionDate);

            $custody = Custody::create([
                'code' => $code,
                'category_id' => ! empty($data['category_id']) ? (int) $data['category_id'] : null,
                'employee_id' => $employeeId,
                'item_name' => $data['item_name'],
                'brand' => $data['brand'] ?? null,
                'model' => $data['model'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'purchase_date' => $data['purchase_date'] ?? null,
                'received_date' => $employeeId ? $actionDate : null,
                'return_date' => null,
                'condition' => $condition,
                'status' => $employeeId ? CustodyStatus::Assigned->value : CustodyStatus::Available->value,
                'estimated_value' => $data['estimated_value'] ?? 0,
                'source_type' => CustodySourceType::Manual->value,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $custody,
                action: CustodyLogAction::Created,
                actionDate: $actionDate,
                performedBy: $userId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            if ($employeeId !== null) {
                $this->recordLog(
                    custody: $custody,
                    action: CustodyLogAction::Assigned,
                    actionDate: $actionDate,
                    performedBy: $userId,
                    toEmployeeId: $employeeId,
                    condition: $condition,
                    notes: $data['assign_notes'] ?? $data['notes'] ?? 'تسليم فوري عند إنشاء العهدة'
                );
            }

            return $this->find($custody->id);
        });
    }

    /**
     * تعديل البيانات الوصفية للعهدة (بدون تجاوز مسار الحركات)
     */
    public function update(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'category_id' => array_key_exists('category_id', $data)
                    ? ($data['category_id'] ? (int) $data['category_id'] : null)
                    : $locked->category_id,
                'item_name' => $data['item_name'] ?? $locked->item_name,
                'brand' => array_key_exists('brand', $data) ? $data['brand'] : $locked->brand,
                'model' => array_key_exists('model', $data) ? $data['model'] : $locked->model,
                'reference_number' => array_key_exists('reference_number', $data)
                    ? $data['reference_number']
                    : $locked->reference_number,
                'purchase_date' => array_key_exists('purchase_date', $data)
                    ? $data['purchase_date']
                    : $locked->purchase_date,
                'estimated_value' => array_key_exists('estimated_value', $data)
                    ? $data['estimated_value']
                    : $locked->estimated_value,
                'condition' => $data['condition'] ?? $locked->condition?->value ?? CustodyCondition::Good->value,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'updated_by' => $userId,
            ]);

            return $this->find($locked->id);
        });
    }

    public function delete(Custody $custody): bool
    {
        if ($custody->status === CustodyStatus::Assigned) {
            throw new RuntimeException('لا يمكن حذف عهدة ما زالت بعهدة موظف؛ يجب إرجاعها أولاً.');
        }

        if ($custody->status === CustodyStatus::ReturnedToWarehouse) {
            throw new RuntimeException('لا يمكن حذف عهدة تم إرجاعها للمخزن حفاظاً على سجل الحركات المخزنية.');
        }

        return (bool) $custody->delete();
    }

    /**
     * تسليم عهدة متاحة لموظف
     */
    public function assign(Custody $custody, int $employeeId, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $employeeId, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustodyStatus::Available) {
                throw new RuntimeException("لا يمكن تسليم العهدة لأن حالتها الحالية ({$locked->status->label()}) ليست متاحة.");
            }

            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();
            $condition = $data['condition'] ?? $locked->condition?->value ?? CustodyCondition::Good->value;

            $locked->update([
                'employee_id' => $employeeId,
                'received_date' => $actionDate,
                'return_date' => null,
                'condition' => $condition,
                'status' => CustodyStatus::Assigned->value,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Assigned,
                actionDate: $actionDate,
                performedBy: $userId,
                toEmployeeId: $employeeId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * إرجاع عهدة من موظف (سواء لسجل العهد المتاحة، للصيانة/التلف، أو إرجاع فعلي للمخزن)
     */
    public function returnFromEmployee(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustodyStatus::Assigned || $locked->employee_id === null) {
                throw new RuntimeException('هذه العهدة ليست مُسلمة لموظف حالياً.');
            }

            $fromEmployeeId = (int) $locked->employee_id;
            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();
            $condition = $data['condition'] ?? $locked->condition?->value ?? CustodyCondition::Good->value;
            $returnToWarehouse = filter_var($data['return_to_warehouse'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($returnToWarehouse) {
                if (! $locked->canReturnToWarehouse()) {
                    throw new RuntimeException('لا يمكن إرجاع هذه العهدة للمخزن لأنها لم تُصرف من المخزن ولا ترتبط بصنف مخزني.');
                }

                $targetWarehouseId = ! empty($data['warehouse_id'])
                    ? (int) $data['warehouse_id']
                    : $locked->warehouse_id;

                if ($targetWarehouseId === null) {
                    throw new RuntimeException('يجب تحديد المخزن المستلم لإتمام عملية الإرجاع للمخزن.');
                }

                $this->stockMovementService->recordMovement(
                    productId: (int) $locked->product_id,
                    warehouseId: $targetWarehouseId,
                    productUnitId: (int) $locked->product_unit_id,
                    movementType: 'in',
                    quantity: 1.0,
                    unitCost: (float) $locked->estimated_value,
                    reference: $locked,
                    locationId: null,
                    batchId: null,
                    serialId: $locked->stock_serial_id ? (int) $locked->stock_serial_id : null,
                    notes: $data['notes'] ?? "إرجاع عهدة ({$locked->code}) للمخزن",
                    userId: $userId
                );

                if ($locked->stock_serial_id !== null) {
                    StockSerial::whereKey($locked->stock_serial_id)->update([
                        'status' => StockSerialStatus::IN_STOCK->value,
                        'warehouse_id' => $targetWarehouseId,
                    ]);
                }

                $locked->update([
                    'employee_id' => null,
                    'return_date' => $actionDate,
                    'condition' => $condition,
                    'warehouse_id' => $targetWarehouseId,
                    'status' => CustodyStatus::ReturnedToWarehouse->value,
                    'updated_by' => $userId,
                ]);

                $this->recordLog(
                    custody: $locked,
                    action: CustodyLogAction::ReturnedToWarehouse,
                    actionDate: $actionDate,
                    performedBy: $userId,
                    fromEmployeeId: $fromEmployeeId,
                    warehouseId: $targetWarehouseId,
                    condition: $condition,
                    notes: $data['notes'] ?? 'إرجاع العهدة إلى المخزن'
                );

                return $this->find($locked->id);
            }

            // الإرجاع العادي إلى عهد الشركة (متاحة / تحت الصيانة / تالفة)
            $targetStatus = $data['target_status'] ?? CustodyStatus::Available->value;
            $allowedTargets = [
                CustodyStatus::Available->value,
                CustodyStatus::InMaintenance->value,
                CustodyStatus::Damaged->value,
            ];

            if (! in_array($targetStatus, $allowedTargets, true)) {
                throw new RuntimeException('الحالة المستهدفة بعد الإرجاع غير صالحة.');
            }

            $locked->update([
                'employee_id' => null,
                'return_date' => $actionDate,
                'condition' => $condition,
                'status' => $targetStatus,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Returned,
                actionDate: $actionDate,
                performedBy: $userId,
                fromEmployeeId: $fromEmployeeId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * نقل العهدة مباشرة من موظف إلى موظف آخر في خطوة واحدة
     */
    public function transfer(Custody $custody, int $toEmployeeId, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $toEmployeeId, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustodyStatus::Assigned || $locked->employee_id === null) {
                throw new RuntimeException('لا يمكن نقل العهدة لأنها ليست بعهدة موظف حالياً.');
            }

            $fromEmployeeId = (int) $locked->employee_id;

            if ($fromEmployeeId === $toEmployeeId) {
                throw new RuntimeException('الموظف المستلم هو نفس الموظف الحالي للعهدة.');
            }

            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();
            $condition = $data['condition'] ?? $locked->condition?->value ?? CustodyCondition::Good->value;

            $locked->update([
                'employee_id' => $toEmployeeId,
                'received_date' => $actionDate,
                'return_date' => null,
                'condition' => $condition,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Transferred,
                actionDate: $actionDate,
                performedBy: $userId,
                fromEmployeeId: $fromEmployeeId,
                toEmployeeId: $toEmployeeId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * إرسال العهدة إلى الصيانة
     */
    public function sendToMaintenance(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            $allowed = [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::Damaged];
            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("لا يمكن إرسال العهدة للصيانة في حالتها الحالية ({$locked->status->label()}).");
            }

            $fromEmployeeId = $locked->employee_id ? (int) $locked->employee_id : null;
            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();
            $condition = $data['condition'] ?? $locked->condition?->value ?? CustodyCondition::Fair->value;

            $locked->update([
                'employee_id' => null,
                'return_date' => $fromEmployeeId ? $actionDate : $locked->return_date,
                'condition' => $condition,
                'status' => CustodyStatus::InMaintenance->value,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::MaintenanceIn,
                actionDate: $actionDate,
                performedBy: $userId,
                fromEmployeeId: $fromEmployeeId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * استلام العهدة من الصيانة (وإعادتها متاحة أو تسليمها مباشرة لموظف)
     */
    public function returnFromMaintenance(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustodyStatus::InMaintenance) {
                throw new RuntimeException('هذه العهدة ليست تحت الصيانة حالياً.');
            }

            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();
            $condition = $data['condition'] ?? CustodyCondition::Good->value;
            $assignEmployeeId = ! empty($data['employee_id']) ? (int) $data['employee_id'] : null;

            $newStatus = $assignEmployeeId
                ? CustodyStatus::Assigned->value
                : ($data['target_status'] ?? CustodyStatus::Available->value);

            if (! $assignEmployeeId && ! in_array($newStatus, [CustodyStatus::Available->value, CustodyStatus::Damaged->value], true)) {
                throw new RuntimeException('الحالة المستهدفة بعد الصيانة يجب أن تكون متاحة أو تالفة.');
            }

            $locked->update([
                'employee_id' => $assignEmployeeId,
                'received_date' => $assignEmployeeId ? $actionDate : $locked->received_date,
                'return_date' => $assignEmployeeId ? null : $locked->return_date,
                'condition' => $condition,
                'status' => $newStatus,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::MaintenanceOut,
                actionDate: $actionDate,
                performedBy: $userId,
                toEmployeeId: $assignEmployeeId,
                condition: $condition,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تسجيل تلف العهدة
     */
    public function markAsDamaged(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            $allowed = [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::InMaintenance];
            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("لا يمكن تسجيل التلف للعهدة في حالتها الحالية ({$locked->status->label()}).");
            }

            $fromEmployeeId = $locked->employee_id ? (int) $locked->employee_id : null;
            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();

            $locked->update([
                'employee_id' => null,
                'return_date' => $fromEmployeeId ? $actionDate : $locked->return_date,
                'condition' => CustodyCondition::Poor->value,
                'status' => CustodyStatus::Damaged->value,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Damaged,
                actionDate: $actionDate,
                performedBy: $userId,
                fromEmployeeId: $fromEmployeeId,
                condition: CustodyCondition::Poor->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تسجيل فقدان العهدة
     */
    public function markAsLost(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            $allowed = [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::InMaintenance];
            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("لا يمكن تسجيل الفقدان للعهدة في حالتها الحالية ({$locked->status->label()}).");
            }

            $fromEmployeeId = $locked->employee_id ? (int) $locked->employee_id : null;
            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();

            $locked->update([
                'employee_id' => null,
                'return_date' => null,
                'status' => CustodyStatus::Lost->value,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Lost,
                actionDate: $actionDate,
                performedBy: $userId,
                fromEmployeeId: $fromEmployeeId,
                condition: $locked->condition?->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تكهين / استبعاد العهدة نهائياً من الخدمة
     */
    public function retire(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();

            $allowed = [CustodyStatus::Available, CustodyStatus::Damaged, CustodyStatus::InMaintenance];
            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("لا يمكن تكهين العهدة في حالتها الحالية ({$locked->status->label()}). يجب إرجاعها أولاً إذا كانت بعهدة موظف.");
            }

            $actionDate = ! empty($data['action_date'])
                ? Carbon::parse($data['action_date'])->toDateString()
                : Carbon::today()->toDateString();

            $locked->update([
                'status' => CustodyStatus::Retired->value,
                'updated_by' => $userId,
            ]);

            $this->recordLog(
                custody: $locked,
                action: CustodyLogAction::Retired,
                actionDate: $actionDate,
                performedBy: $userId,
                condition: $locked->condition?->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تحويل بنود إذن صرف مخزني مرحّل (PurchaseIssue) إلى عهد عينية على موظف
     * بدون أي خصم مخزني مزدوج، ومع ربطها بالمخزن لإتاحة الإرجاع للمخزن مستقبلاً
     *
     * @return Collection<int, Custody>
     */
    public function createFromPurchaseIssue(
        int $purchaseIssueId,
        int $employeeId,
        array $data,
        int $userId
    ): Collection {
        return DB::transaction(function () use ($purchaseIssueId, $employeeId, $data, $userId): Collection {
            $issue = PurchaseIssue::with([
                'warehouse',
                'items.product',
                'items.productUnit',
                'items.serials.serial',
            ])->lockForUpdate()->findOrFail($purchaseIssueId);

            if ($issue->status !== IssueStatus::ISSUED) {
                throw new RuntimeException('يجب أن يكون إذن الصرف المخزني مؤكداً (منصرفاً) قبل تسجيله كعهدة.');
            }

            $employee = Employee::findOrFail($employeeId);
            $categoryId = ! empty($data['category_id']) ? (int) $data['category_id'] : null;
            $condition = $data['condition'] ?? CustodyCondition::New->value;
            $actionDate = ! empty($data['received_date'])
                ? Carbon::parse($data['received_date'])->toDateString()
                : ($issue->issue_date ? $issue->issue_date->toDateString() : Carbon::today()->toDateString());

            $selectedItemIds = ! empty($data['item_ids']) && is_array($data['item_ids'])
                ? array_map('intval', $data['item_ids'])
                : null;

            $items = $selectedItemIds
                ? $issue->items->whereIn('id', $selectedItemIds)
                : $issue->items;

            if ($items->isEmpty()) {
                throw new RuntimeException('لا توجد بنود صالحة للتحويل إلى عهدة في إذن الصرف المحدد.');
            }

            $createdCustodies = collect();

            foreach ($items as $item) {
                $existingCount = Custody::where('purchase_issue_item_id', $item->id)->count();
                $productName = $item->product?->name ?? 'صنف مخزني';
                $unitCost = (float) ($item->unit_cost ?? 0);

                // حالة الأصناف المتتبعة برقم تسلسلي (Serial)
                if ($item->serials && $item->serials->isNotEmpty()) {
                    $existingSerialIds = Custody::where('purchase_issue_item_id', $item->id)
                        ->whereNotNull('stock_serial_id')
                        ->pluck('stock_serial_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    foreach ($item->serials as $docSerial) {
                        $serial = $docSerial->serial;
                        if (! $serial || in_array((int) $serial->id, $existingSerialIds, true)) {
                            continue;
                        }

                        $custody = $this->createSingleIssueCustody(
                            issue: $issue,
                            item: $item,
                            employeeId: (int) $employee->id,
                            categoryId: $categoryId,
                            itemName: $productName,
                            referenceNumber: $serial->serial_number,
                            stockSerialId: (int) $serial->id,
                            estimatedValue: $unitCost,
                            condition: $condition,
                            actionDate: $actionDate,
                            notes: $data['notes'] ?? "مصروفة بموجب إذن صرف رقم {$issue->issue_number}",
                            userId: $userId
                        );

                        $createdCustodies->push($custody);
                    }

                    continue;
                }

                // حالة الأصناف غير المتتبعة بسيريال (إنشاء عهدة لكل وحدة عددية متبقية)
                $totalUnits = (int) round((float) $item->quantity);
                $remainingUnits = max(0, $totalUnits - $existingCount);

                if ($remainingUnits <= 0) {
                    continue;
                }

                for ($i = 0; $i < $remainingUnits; $i++) {
                    $custody = $this->createSingleIssueCustody(
                        issue: $issue,
                        item: $item,
                        employeeId: (int) $employee->id,
                        categoryId: $categoryId,
                        itemName: $productName,
                        referenceNumber: null,
                        stockSerialId: null,
                        estimatedValue: $unitCost,
                        condition: $condition,
                        actionDate: $actionDate,
                        notes: $data['notes'] ?? "مصروفة بموجب إذن صرف رقم {$issue->issue_number}",
                        userId: $userId
                    );

                    $createdCustodies->push($custody);
                }
            }

            if ($createdCustodies->isEmpty()) {
                throw new RuntimeException('جميع بنود إذن الصرف المحددة تم تسجيلها كعهد مسبقاً.');
            }

            return $createdCustodies->map(fn (Custody $custody) => $this->find($custody->id));
        });
    }

    /**
     * فحص حالة إخلاء الطرف للموظف (العهد المفتوحة بذمته حالياً)
     *
     * @return array{
     *     employee_id: int,
     *     is_clear: bool,
     *     active_custodies_count: int,
     *     total_estimated_value: float,
     *     custodies: \Illuminate\Database\Eloquent\Collection<int, Custody>
     * }
     */
    public function getEmployeeClearanceStatus(int $employeeId): array
    {
        $activeCustodies = Custody::query()
            ->with(['category', 'warehouse'])
            ->assignedTo($employeeId)
            ->orderBy('received_date')
            ->get();

        return [
            'employee_id' => $employeeId,
            'is_clear' => $activeCustodies->isEmpty(),
            'active_custodies_count' => $activeCustodies->count(),
            'total_estimated_value' => round((float) $activeCustodies->sum('estimated_value'), 2),
            'custodies' => $activeCustodies,
        ];
    }

    /**
     * ملخص إحصائي سريع للوحة تحكم العهد
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $counts = Custody::query()
            ->select('status', DB::raw('COUNT(*) as total_count'), DB::raw('COALESCE(SUM(estimated_value), 0) as total_value'))
            ->groupBy('status')
            ->get()
            ->keyBy(fn ($row) => $row->status instanceof CustodyStatus ? $row->status->value : (string) $row->status);

        $byStatus = [];
        $totalCount = 0;
        $totalValue = 0.0;

        foreach (CustodyStatus::cases() as $status) {
            $row = $counts->get($status->value);
            $count = $row ? (int) $row->total_count : 0;
            $value = $row ? round((float) $row->total_value, 2) : 0.0;

            $byStatus[$status->value] = [
                'status' => $status->value,
                'label' => $status->label(),
                'count' => $count,
                'estimated_value' => $value,
            ];

            $totalCount += $count;
            $totalValue += $value;
        }

        return [
            'total_count' => $totalCount,
            'total_estimated_value' => round($totalValue, 2),
            'assigned_count' => $byStatus[CustodyStatus::Assigned->value]['count'],
            'available_count' => $byStatus[CustodyStatus::Available->value]['count'],
            'in_maintenance_count' => $byStatus[CustodyStatus::InMaintenance->value]['count'],
            'damaged_or_lost_count' => $byStatus[CustodyStatus::Damaged->value]['count'] + $byStatus[CustodyStatus::Lost->value]['count'],
            'returned_to_warehouse_count' => $byStatus[CustodyStatus::ReturnedToWarehouse->value]['count'],
            'by_status' => array_values($byStatus),
        ];
    }

    protected function createSingleIssueCustody(
        PurchaseIssue $issue,
        mixed $item,
        int $employeeId,
        ?int $categoryId,
        string $itemName,
        ?string $referenceNumber,
        ?int $stockSerialId,
        float $estimatedValue,
        string $condition,
        string $actionDate,
        ?string $notes,
        int $userId
    ): Custody {
        $code = $this->generateCustodyCode($actionDate);

        $custody = Custody::create([
            'code' => $code,
            'category_id' => $categoryId,
            'employee_id' => $employeeId,
            'item_name' => $itemName,
            'reference_number' => $referenceNumber,
            'received_date' => $actionDate,
            'return_date' => null,
            'condition' => $condition,
            'status' => CustodyStatus::Assigned->value,
            'estimated_value' => $estimatedValue,
            'source_type' => CustodySourceType::PurchaseIssue->value,
            'purchase_issue_id' => $issue->id,
            'purchase_issue_item_id' => $item->id,
            'warehouse_id' => $issue->warehouse_id,
            'product_id' => $item->product_id,
            'product_unit_id' => $item->product_unit_id,
            'stock_serial_id' => $stockSerialId,
            'notes' => $notes,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $this->recordLog(
            custody: $custody,
            action: CustodyLogAction::Created,
            actionDate: $actionDate,
            performedBy: $userId,
            warehouseId: $issue->warehouse_id ? (int) $issue->warehouse_id : null,
            condition: $condition,
            notes: $notes
        );

        $this->recordLog(
            custody: $custody,
            action: CustodyLogAction::Assigned,
            actionDate: $actionDate,
            performedBy: $userId,
            toEmployeeId: $employeeId,
            warehouseId: $issue->warehouse_id ? (int) $issue->warehouse_id : null,
            condition: $condition,
            notes: $notes
        );

        return $custody;
    }

    protected function recordLog(
        Custody $custody,
        CustodyLogAction $action,
        string $actionDate,
        int $performedBy,
        ?int $fromEmployeeId = null,
        ?int $toEmployeeId = null,
        ?int $warehouseId = null,
        ?string $condition = null,
        ?string $notes = null
    ): CustodyLog {
        return CustodyLog::create([
            'custody_id' => $custody->id,
            'action' => $action->value,
            'from_employee_id' => $fromEmployeeId,
            'to_employee_id' => $toEmployeeId,
            'warehouse_id' => $warehouseId,
            'action_date' => $actionDate,
            'condition' => $condition,
            'notes' => $notes,
            'performed_by' => $performedBy,
        ]);
    }

    protected function generateCustodyCode(string $date): string
    {
        if (Schema::hasTable('sequences')) {
            $exists = DB::table('sequences')
                ->where('model', 'hr_custody')
                ->whereNull('branch_id')
                ->exists();

            if (! $exists) {
                $now = Carbon::now();
                DB::table('sequences')->insert([
                    'model' => 'hr_custody',
                    'branch_id' => null,
                    'format' => 'CUS-{Y}-{0000}',
                    'reset_frequency' => 'yearly',
                    'next_value' => 1,
                    'current_year' => $now->year,
                    'current_month' => $now->month,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $this->sequenceService->generateNumber('hr_custody', null, null, $date);
        }

        return 'CUS-' . Carbon::parse($date)->format('Y') . '-' . str_pad((string) (Custody::withTrashed()->count() + 1), 4, '0', STR_PAD_LEFT);
    }
}
