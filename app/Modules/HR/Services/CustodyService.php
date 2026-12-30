<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Core\Services\SequenceService;
use App\Modules\HR\Enums\CustodyCondition;
use App\Modules\HR\Enums\CustodyLogAction;
use App\Modules\HR\Enums\CustodySourceType;
use App\Modules\HR\Enums\CustodyStatus;
use App\Modules\HR\Models\Custody;
use App\Modules\HR\Models\CustodyHolding;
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

/**
 * العهدة صنف له كمية، وكل جزء من الكمية له مكان في hr_custody_holdings (المخزن، موظف، صيانة...).
 * كل حركة تنقل عدداً من القطع من مكان إلى مكان داخل قفل واحد، فمجموع الأماكن يساوي كمية العهدة دائماً.
 */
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
                'holdings.employee.department',
                'holdings.employee.position',
                'holdings.warehouse',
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
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('holdings', fn (Builder $holding) => $holding
                        ->where('status', CustodyStatus::Assigned->value)
                        ->whereHas('employee', fn (Builder $employee) => $employee
                            ->where(fn (Builder $name) => $name
                                ->where('full_name', 'like', "%{$search}%")
                                ->orWhere('employee_number', 'like', "%{$search}%"))));
            });
        }

        // أصناف سبق إدخالها بنفس الاسم ويمكن زيادة كميتها، ولو اختلف رسم الهمزة أو التاء المربوطة
        if (! empty($filters['similar_name'])) {
            $letters = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي'];
            $column = 'item_name';
            $bindings = [];
            foreach ($letters as $letter => $plain) {
                $column = "REPLACE({$column}, ?, ?)";
                array_push($bindings, $letter, $plain);
            }
            $bindings[] = '%' . addcslashes(strtr((string) $filters['similar_name'], $letters), '\\%_') . '%';

            $query->whereRaw("{$column} LIKE ?", $bindings)
                ->where('source_type', CustodySourceType::Manual->value)
                ->where(fn (Builder $serial) => $serial->whereNull('reference_number')->orWhere('reference_number', ''))
                ->whereNull('stock_serial_id');
        }

        // الحالة والموظف والحالة الفيزيائية تخص نفس الجزء من الكمية، فتُفحص معاً
        if (! empty($filters['status']) || ! empty($filters['condition']) || ! empty($filters['employee_id'])) {
            $query->whereHas('holdings', function (Builder $holding) use ($filters): void {
                if (! empty($filters['status'])) {
                    $holding->whereIn('status', $filters['status'] === 'damaged_or_lost'
                        ? [CustodyStatus::Damaged->value, CustodyStatus::Lost->value]
                        : [(string) $filters['status']]);
                }

                if (! empty($filters['condition'])) {
                    $holding->where('condition', (string) $filters['condition']);
                }

                if (! empty($filters['employee_id'])) {
                    $holding->where('employee_id', (int) $filters['employee_id']);
                }
            });
        }

        if (! empty($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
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
            'holdings.employee.department',
            'holdings.employee.position',
            'holdings.warehouse',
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
     * إنشاء عهدة بكميتها في مخزن العهد، مع تسليم كلها أو بعضها لموظف في نفس الخطوة عند الطلب
     */
    public function create(array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($data, $userId): Custody {
            $quantity = (int) ($data['quantity'] ?? 1);
            $this->assertSerialFitsQuantity($data['reference_number'] ?? null, $quantity);

            $employeeId = ! empty($data['employee_id']) ? (int) $data['employee_id'] : null;
            $actionDate = $this->dateFrom($data, 'received_date');
            $condition = $data['condition'] ?? CustodyCondition::Good->value;

            $custody = Custody::create([
                'code' => ! empty($data['code']) ? (string) $data['code'] : $this->generateCustodyCode($actionDate),
                'category_id' => ! empty($data['category_id']) ? (int) $data['category_id'] : null,
                'item_name' => $data['item_name'],
                'brand' => $data['brand'] ?? null,
                'model' => $data['model'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'quantity' => $quantity,
                'purchase_date' => $data['purchase_date'] ?? null,
                'estimated_value' => $data['estimated_value'] ?? 0,
                'source_type' => CustodySourceType::Manual->value,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $inStore = $this->openInStore($custody, $quantity, $condition, $actionDate, $userId, $data['notes'] ?? null);

            if ($employeeId !== null) {
                $this->relocate(
                    custody: $custody,
                    from: $inStore,
                    quantity: $this->piecesFrom($inStore, ['quantity' => $data['assign_quantity'] ?? $quantity]),
                    status: CustodyStatus::Assigned,
                    action: CustodyLogAction::Assigned,
                    actionDate: $actionDate,
                    userId: $userId,
                    condition: $condition,
                    toEmployeeId: $employeeId,
                    notes: $data['assign_notes'] ?? $data['notes'] ?? 'تسليم فوري عند إنشاء العهدة'
                );
            }

            return $this->find($custody->id);
        });
    }

    /**
     * أجهزة متشابهة لكل منها رقم تسلسلي: إدخال واحد ينشئ عهدة مستقلة لكل رقم
     *
     * @param  array<int, string>  $serialNumbers
     * @return Collection<int, Custody>
     */
    public function createWithSerials(array $data, array $serialNumbers, int $userId): Collection
    {
        unset($data['code'], $data['quantity'], $data['assign_quantity']);

        return DB::transaction(fn (): Collection => collect($serialNumbers)->map(
            fn (string $serialNumber): Custody => $this->create([...$data, 'reference_number' => $serialNumber], $userId)
        ));
    }

    /**
     * تعديل البيانات الوصفية للعهدة (بدون تجاوز مسار الحركات)
     */
    public function update(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);

            $referenceNumber = array_key_exists('reference_number', $data)
                ? $data['reference_number']
                : $locked->reference_number;
            $this->assertSerialFitsQuantity($referenceNumber, $locked->quantity);

            $locked->update([
                'category_id' => array_key_exists('category_id', $data)
                    ? ($data['category_id'] ? (int) $data['category_id'] : null)
                    : $locked->category_id,
                'item_name' => $data['item_name'] ?? $locked->item_name,
                'brand' => array_key_exists('brand', $data) ? $data['brand'] : $locked->brand,
                'model' => array_key_exists('model', $data) ? $data['model'] : $locked->model,
                'reference_number' => $referenceNumber,
                'purchase_date' => array_key_exists('purchase_date', $data)
                    ? $data['purchase_date']
                    : $locked->purchase_date,
                'estimated_value' => array_key_exists('estimated_value', $data)
                    ? $data['estimated_value']
                    : $locked->estimated_value,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'updated_by' => $userId,
            ]);

            // الكمية الموزعة لها أكثر من حالة، فتتغير حالة كل جزء بحركته لا من شاشة التعديل
            if (! empty($data['condition']) && $locked->holdings()->count() === 1) {
                $locked->holdings()->update(['condition' => $data['condition']]);
            }

            return $this->find($locked->id);
        });
    }

    public function delete(Custody $custody): bool
    {
        return DB::transaction(function () use ($custody): bool {
            $locked = $this->lock($custody);
            $statuses = $locked->holdings()->pluck('status');

            if ($statuses->contains(CustodyStatus::Assigned)) {
                throw new RuntimeException('لا يمكن حذف عهدة ما زالت بعهدة موظف؛ يجب إرجاعها أولاً.');
            }

            if ($statuses->contains(CustodyStatus::ReturnedToWarehouse)) {
                throw new RuntimeException('لا يمكن حذف عهدة تم إرجاعها للمخزن حفاظاً على سجل الحركات المخزنية.');
            }

            return (bool) $locked->delete();
        });
    }

    /**
     * زيادة كمية عهدة موجودة (شراء دفعة جديدة من نفس الصنف)
     */
    public function addQuantity(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $this->assertQuantityIsEditable($locked);

            $this->growInStore(
                $locked,
                (int) $data['quantity'],
                $data['condition'] ?? CustodyCondition::New->value,
                $this->dateFrom($data),
                $userId,
                $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تصحيح الكمية المسجلة بالخطأ. النقص يؤخذ مما في المخزن فقط، ولا يمس ما سُلّم
     */
    public function correctQuantity(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $this->assertQuantityIsEditable($locked);

            $difference = (int) $data['quantity'] - $locked->quantity;
            $actionDate = $this->dateFrom($data);
            $notes = $data['notes'] ?? 'تصحيح الكمية المسجلة';

            if ($difference > 0) {
                $this->growInStore($locked, $difference, $data['condition'] ?? CustodyCondition::Good->value, $actionDate, $userId, $notes);
            } elseif ($difference < 0) {
                $this->shrinkInStore($locked, -$difference, $actionDate, $userId, $notes);
            }

            return $this->find($locked->id);
        });
    }

    /**
     * تسليم كمية من مخزن العهد لموظف
     */
    public function assign(Custody $custody, int $employeeId, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $employeeId, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor($locked, $data, [CustodyStatus::Available], 'لا يمكن تسليم العهدة لأنه لا توجد كمية منها في المخزن.');

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::Assigned,
                action: CustodyLogAction::Assigned,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $data['condition'] ?? $from->condition->value,
                toEmployeeId: $employeeId,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * إرجاع كمية من موظف إلى مخزن العهد أو الصيانة أو التالف، أو إرجاعها فعلياً إلى مخزن البضاعة الذي صُرفت منه
     */
    public function returnFromEmployee(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);

            if (filter_var($data['return_to_warehouse'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $this->returnToStock($locked, $data, $userId);

                return $this->find($locked->id);
            }

            $from = $this->holdingFor($locked, $data, [CustodyStatus::Assigned], 'هذه العهدة ليست مُسلمة لموظف حالياً.');
            $targetStatus = CustodyStatus::tryFrom((string) ($data['target_status'] ?? CustodyStatus::Available->value));
            $allowedTargets = [CustodyStatus::Available, CustodyStatus::InMaintenance, CustodyStatus::Damaged];

            if (! in_array($targetStatus, $allowedTargets, true)) {
                throw new RuntimeException('الحالة المستهدفة بعد الإرجاع غير صالحة.');
            }

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: $targetStatus,
                action: match ($targetStatus) {
                    CustodyStatus::InMaintenance => CustodyLogAction::MaintenanceIn,
                    CustodyStatus::Damaged => CustodyLogAction::Damaged,
                    default => CustodyLogAction::Returned,
                },
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $data['condition'] ?? $from->condition->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * نقل كمية مباشرة من موظف إلى موظف آخر في خطوة واحدة
     */
    public function transfer(Custody $custody, int $toEmployeeId, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $toEmployeeId, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor($locked, $data, [CustodyStatus::Assigned], 'لا يمكن نقل العهدة لأنها ليست بعهدة موظف حالياً.');

            if ($from->employee_id === $toEmployeeId) {
                throw new RuntimeException('الموظف المستلم هو نفس الموظف الحالي للعهدة.');
            }

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::Assigned,
                action: CustodyLogAction::Transferred,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $data['condition'] ?? $from->condition->value,
                toEmployeeId: $toEmployeeId,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * إرسال كمية إلى الصيانة
     */
    public function sendToMaintenance(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor(
                $locked,
                $data,
                [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::Damaged],
                'لا توجد كمية من العهدة يمكن إرسالها للصيانة.'
            );

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::InMaintenance,
                action: CustodyLogAction::MaintenanceIn,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $data['condition'] ?? $from->condition->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * استلام كمية من الصيانة (وإعادتها للمخزن أو تسليمها مباشرة لموظف)
     */
    public function returnFromMaintenance(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor($locked, $data, [CustodyStatus::InMaintenance], 'هذه العهدة ليست تحت الصيانة حالياً.');
            $assignEmployeeId = ! empty($data['employee_id']) ? (int) $data['employee_id'] : null;

            $newStatus = $assignEmployeeId
                ? CustodyStatus::Assigned
                : CustodyStatus::tryFrom((string) ($data['target_status'] ?? CustodyStatus::Available->value));

            if (! $assignEmployeeId && ! in_array($newStatus, [CustodyStatus::Available, CustodyStatus::Damaged], true)) {
                throw new RuntimeException('الحالة المستهدفة بعد الصيانة يجب أن تكون متاحة أو تالفة.');
            }

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: $newStatus,
                action: CustodyLogAction::MaintenanceOut,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $data['condition'] ?? CustodyCondition::Good->value,
                toEmployeeId: $assignEmployeeId,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تسجيل تلف كمية
     */
    public function markAsDamaged(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor(
                $locked,
                $data,
                [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::InMaintenance],
                'لا توجد كمية من العهدة يمكن تسجيل تلفها.'
            );

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::Damaged,
                action: CustodyLogAction::Damaged,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: CustodyCondition::Poor->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تسجيل فقدان كمية
     */
    public function markAsLost(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor(
                $locked,
                $data,
                [CustodyStatus::Available, CustodyStatus::Assigned, CustodyStatus::InMaintenance],
                'لا توجد كمية من العهدة يمكن تسجيل فقدانها.'
            );

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::Lost,
                action: CustodyLogAction::Lost,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $from->condition->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * استبعاد كمية نهائياً من الخدمة، أو تسجيل أنها استُهلكت عند الموظف ولا تُرد (زي، أحذية سلامة...)
     */
    public function retire(Custody $custody, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor(
                $locked,
                $data,
                [CustodyStatus::Available, CustodyStatus::Damaged, CustodyStatus::InMaintenance, CustodyStatus::Assigned],
                'لا توجد كمية من العهدة يمكن استبعادها.'
            );

            $this->relocate(
                custody: $locked,
                from: $from,
                quantity: $this->piecesFrom($from, $data),
                status: CustodyStatus::Retired,
                action: $from->status === CustodyStatus::Assigned ? CustodyLogAction::Consumed : CustodyLogAction::Retired,
                actionDate: $this->dateFrom($data),
                userId: $userId,
                condition: $from->condition->value,
                notes: $data['notes'] ?? null
            );

            return $this->find($locked->id);
        });
    }

    /**
     * تسليم عدة أصناف لموظف واحد في عملية واحدة: إما تُسلَّم كلها أو لا يُسلَّم شيء
     *
     * @param  array<int, array{custody_id: int, holding_id?: int|null, quantity?: int|null}>  $lines
     */
    public function assignManyToEmployee(int $employeeId, array $lines, array $data, int $userId): void
    {
        DB::transaction(function () use ($employeeId, $lines, $data, $userId): void {
            foreach (collect($lines)->sortBy('custody_id') as $line) {
                $this->assign(Custody::findOrFail((int) $line['custody_id']), $employeeId, [
                    'holding_id' => $line['holding_id'] ?? null,
                    'quantity' => $line['quantity'] ?? null,
                    'action_date' => $data['action_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $userId);
            }
        });
    }

    /**
     * توزيع صنف واحد على عدة موظفين في عملية واحدة: إما يُسلَّم لهم كلهم أو لا يُسلَّم شيء
     *
     * @param  array<int, array{employee_id: int, quantity: int}>  $lines
     */
    public function assignToMany(Custody $custody, array $lines, array $data, int $userId): Custody
    {
        return DB::transaction(function () use ($custody, $lines, $data, $userId): Custody {
            $locked = $this->lock($custody);
            $from = $this->holdingFor($locked, $data, [CustodyStatus::Available], 'لا يمكن تسليم العهدة لأنه لا توجد كمية منها في المخزن.');
            $total = (int) array_sum(array_column($lines, 'quantity'));

            if ($total > $from->quantity) {
                throw new RuntimeException("مجموع الكميات ({$total}) أكبر من الموجود في المخزن ({$from->quantity}).");
            }

            foreach ($lines as $line) {
                $this->assign($locked, (int) $line['employee_id'], [
                    'holding_id' => $from->id,
                    'quantity' => $line['quantity'],
                    'action_date' => $data['action_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $userId);
            }

            return $this->find($locked->id);
        });
    }

    /**
     * استلام عهد الموظف دفعة واحدة، ولكل سطر نتيجته
     *
     * @param  array<int, array{holding_id: int, quantity: int, outcome: string, condition?: string|null}>  $lines
     */
    public function receiveFromEmployee(int $employeeId, array $lines, array $data, int $userId): void
    {
        $this->receiveLines(CustodyHolding::heldBy($employeeId), $lines, $data, $userId);
    }

    /**
     * استلام صنف واحد ممن هو عندهم، من موظف أو أكثر
     *
     * @param  array<int, array{holding_id: int, quantity: int, outcome: string, condition?: string|null}>  $lines
     */
    public function receiveCustody(Custody $custody, array $lines, array $data, int $userId): Custody
    {
        $this->receiveLines(
            CustodyHolding::where('custody_id', $custody->id)->where('status', CustodyStatus::Assigned->value),
            $lines,
            $data,
            $userId
        );

        return $this->find($custody->id);
    }

    /**
     * نتيجة كل سطر: سليمة أو صيانة أو تالفة أو مفقودة أو مستهلكة أو لمخزن البضاعة.
     * يجوز تكرار نفس الجزء بأكثر من نتيجة: من ثلاث قطع اثنتان سليمتان وواحدة مفقودة
     *
     * @param  Builder<CustodyHolding>  $receivable  ما يجوز الاستلام منه
     * @param  array<int, array{holding_id: int, quantity: int, outcome: string, condition?: string|null}>  $lines
     */
    protected function receiveLines(Builder $receivable, array $lines, array $data, int $userId): void
    {
        DB::transaction(function () use ($receivable, $lines, $data, $userId): void {
            $holdings = $receivable
                ->with('custody')
                ->whereIn('id', array_column($lines, 'holding_id'))
                ->get()
                ->keyBy('id');

            foreach (collect($lines)->sortBy(fn (array $line): int => $holdings->get($line['holding_id'])?->custody_id ?? 0) as $line) {
                $custody = $holdings->get($line['holding_id'])?->custody
                    ?? throw new RuntimeException('إحدى العهد لم تعد عند الموظف؛ حدّث الصفحة ثم أعد المحاولة.');

                $movement = [
                    'holding_id' => $line['holding_id'],
                    'quantity' => $line['quantity'],
                    'condition' => $line['condition'] ?? null,
                    'action_date' => $data['action_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ];

                match ($line['outcome']) {
                    'available', 'in_maintenance' => $this->returnFromEmployee($custody, [...$movement, 'target_status' => $line['outcome']], $userId),
                    'returned_to_warehouse' => $this->returnFromEmployee($custody, [...$movement, 'return_to_warehouse' => true], $userId),
                    'damaged' => $this->markAsDamaged($custody, $movement, $userId),
                    'lost' => $this->markAsLost($custody, $movement, $userId),
                    'consumed' => $this->retire($custody, $movement, $userId),
                    default => throw new RuntimeException('نتيجة الاستلام غير معروفة.'),
                };
            }
        });
    }

    /**
     * تحويل بنود إذن صرف مخزني مرحّل (PurchaseIssue) إلى عهد عينية بكمياتها، على موظف أو في مخزن العهد لتوزيعها لاحقاً
     * بدون أي خصم مخزني مزدوج، ومع ربطها بالمخزن لإتاحة الإرجاع للمخزن مستقبلاً
     *
     * @return Collection<int, Custody>
     */
    public function createFromPurchaseIssue(
        int $purchaseIssueId,
        ?int $employeeId,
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

            $employee = $employeeId !== null ? Employee::findOrFail($employeeId) : null;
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
                $productName = $item->product?->name ?? 'صنف مخزني';
                $unitCost = (float) ($item->unit_cost ?? 0);

                // حالة الأصناف المتتبعة برقم تسلسلي (Serial): كل رقم عهدة مستقلة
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

                        $createdCustodies->push($this->createIssueCustody(
                            issue: $issue,
                            item: $item,
                            quantity: 1,
                            employeeId: $employee?->id,
                            categoryId: $categoryId,
                            itemName: $productName,
                            referenceNumber: $serial->serial_number,
                            stockSerialId: (int) $serial->id,
                            estimatedValue: $unitCost,
                            condition: $condition,
                            actionDate: $actionDate,
                            notes: $data['notes'] ?? "مصروفة بموجب إذن صرف رقم {$issue->issue_number}",
                            userId: $userId
                        ));
                    }

                    continue;
                }

                // حالة الأصناف غير المتتبعة بسيريال: عهدة واحدة بالكمية التي لم تُسجَّل بعد
                $issuedQuantity = (float) $item->quantity;
                if (floor($issuedQuantity) !== $issuedQuantity) {
                    throw new RuntimeException("كمية الصنف ({$productName}) فيها كسر، والعهدة تُسجَّل بالقطعة الكاملة. اترك هذا البند دون تحديد.");
                }

                $remainingQuantity = (int) $issuedQuantity - (int) Custody::where('purchase_issue_item_id', $item->id)->sum('quantity');
                if ($remainingQuantity <= 0) {
                    continue;
                }

                $createdCustodies->push($this->createIssueCustody(
                    issue: $issue,
                    item: $item,
                    quantity: $remainingQuantity,
                    employeeId: $employee?->id,
                    categoryId: $categoryId,
                    itemName: $productName,
                    referenceNumber: null,
                    stockSerialId: null,
                    estimatedValue: $unitCost,
                    condition: $condition,
                    actionDate: $actionDate,
                    notes: $data['notes'] ?? "مصروفة بموجب إذن صرف رقم {$issue->issue_number}",
                    userId: $userId
                ));
            }

            if ($createdCustodies->isEmpty()) {
                throw new RuntimeException('جميع بنود إذن الصرف المحددة تم تسجيلها كعهد مسبقاً.');
            }

            return $createdCustodies->map(fn (Custody $custody) => $this->find($custody->id));
        });
    }

    /**
     * عدد القطع التي في ذمة الموظف الآن
     */
    public function piecesHeldBy(int $employeeId): int
    {
        return (int) CustodyHolding::heldBy($employeeId)->sum('quantity');
    }

    /**
     * فحص حالة إخلاء الطرف للموظف (العهد المفتوحة بذمته حالياً)
     *
     * @return array{
     *     employee_id: int,
     *     is_clear: bool,
     *     active_custodies_count: int,
     *     total_estimated_value: float,
     *     custodies: \Illuminate\Database\Eloquent\Collection<int, Custody>,
     *     holdings: \Illuminate\Database\Eloquent\Collection<int, CustodyHolding>
     * }
     */
    public function getEmployeeClearanceStatus(int $employeeId): array
    {
        $holdings = CustodyHolding::heldBy($employeeId)
            ->with(['custody.category', 'custody.warehouse'])
            ->orderBy('received_date')
            ->orderBy('id')
            ->get();

        $custodies = Custody::query()
            ->with([
                'category',
                'warehouse',
                'holdings' => fn ($query) => $query
                    ->where('employee_id', $employeeId)
                    ->where('status', CustodyStatus::Assigned->value),
            ])
            ->assignedTo($employeeId)
            ->orderBy('id')
            ->get();

        return [
            'employee_id' => $employeeId,
            'is_clear' => $holdings->isEmpty(),
            'active_custodies_count' => (int) $holdings->sum('quantity'),
            'total_estimated_value' => round((float) $holdings->sum(
                fn (CustodyHolding $holding): float => $holding->quantity * (float) $holding->custody->estimated_value
            ), 2),
            'custodies' => $custodies,
            'holdings' => $holdings,
        ];
    }

    /**
     * كل ما خرج من ذمة الموظف ونتيجته (سليم، تالف، مفقود، منقول لغيره...) لورقة إخلاء الطرف
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, CustodyLog>
     */
    public function getEmployeeSettlements(int $employeeId): \Illuminate\Database\Eloquent\Collection
    {
        return CustodyLog::query()
            ->where('from_employee_id', $employeeId)
            ->with(['custody' => fn ($query) => $query->withTrashed(), 'toEmployee', 'warehouse'])
            ->orderBy('action_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * ملخص إحصائي سريع للوحة تحكم العهد (بعدد القطع)
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $counts = DB::table('hr_custody_holdings as holdings')
            ->join('hr_custodies as custodies', 'custodies.id', '=', 'holdings.custody_id')
            ->whereNull('custodies.deleted_at')
            ->select(
                'holdings.status',
                DB::raw('SUM(holdings.quantity) as total_count'),
                DB::raw('COALESCE(SUM(holdings.quantity * custodies.estimated_value), 0) as total_value')
            )
            ->groupBy('holdings.status')
            ->get()
            ->keyBy('status');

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

    // ==========================
    // أدوات داخلية
    // ==========================

    /**
     * قفل العهدة أول خطوة في كل حركة، فلا تُسلَّم القطعة نفسها مرتين من جهازين
     */
    protected function lock(Custody $custody): Custody
    {
        return Custody::whereKey($custody->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * الجزء الذي تخرج منه الحركة. إن لم يُحدَّد وكان المكان المناسب واحداً يُؤخذ منه مباشرة
     *
     * @param  array<int, CustodyStatus>  $allowed
     */
    protected function holdingFor(Custody $custody, array $data, array $allowed, string $refusal): CustodyHolding
    {
        $holdings = $custody->holdings()->get();

        if (! empty($data['holding_id'])) {
            $holding = $holdings->firstWhere('id', (int) $data['holding_id'])
                ?? throw new RuntimeException('هذه الكمية لم تعد في مكانها؛ حدّث الصفحة ثم أعد المحاولة.');

            return in_array($holding->status, $allowed, true) ? $holding : throw new RuntimeException($refusal);
        }

        $candidates = $holdings->filter(fn (CustodyHolding $holding): bool => in_array($holding->status, $allowed, true));

        return match ($candidates->count()) {
            0 => throw new RuntimeException($refusal),
            1 => $candidates->first(),
            default => throw new RuntimeException('كمية العهدة موزعة على أكثر من مكان؛ حدّد الجزء المقصود.'),
        };
    }

    protected function piecesFrom(CustodyHolding $holding, array $data): int
    {
        $quantity = $data['quantity'] ?? ($holding->quantity === 1 ? 1 : null);

        if ($quantity === null) {
            throw new RuntimeException('حدّد الكمية المطلوبة.');
        }

        $quantity = (int) $quantity;

        if ($quantity < 1 || $quantity > $holding->quantity) {
            throw new RuntimeException("الكمية المطلوبة ({$quantity}) غير متوفرة؛ الموجود {$holding->quantity} فقط.");
        }

        return $quantity;
    }

    /**
     * نقل عدد من القطع من مكان إلى مكان مع تسجيل الحركة
     */
    protected function relocate(
        Custody $custody,
        CustodyHolding $from,
        int $quantity,
        CustodyStatus $status,
        CustodyLogAction $action,
        string $actionDate,
        int $userId,
        string $condition,
        ?int $toEmployeeId = null,
        ?int $warehouseId = null,
        ?string $notes = null
    ): void {
        $fromEmployeeId = $from->employee_id;
        $receivedDate = $from->received_date?->toDateString();

        if ($receivedDate !== null && $actionDate < $receivedDate) {
            throw new RuntimeException("تاريخ الحركة ({$actionDate}) قبل تاريخ استلام الموظف لعهدة ({$custody->item_name}) في {$receivedDate}.");
        }

        // تاريخ الإرجاع يخص ما رجع من موظف، والمفقود لم يرجع
        $returnDate = match (true) {
            $status === CustodyStatus::Assigned, $status === CustodyStatus::Lost => null,
            $fromEmployeeId !== null => $actionDate,
            default => $from->return_date?->toDateString(),
        };

        $this->take($from, $quantity);
        $this->place($custody, $quantity, $status, $condition, $toEmployeeId, $warehouseId, $toEmployeeId ? $actionDate : null, $returnDate);

        $custody->update(['updated_by' => $userId]);

        $this->recordLog(
            custody: $custody,
            action: $action,
            quantity: $quantity,
            actionDate: $actionDate,
            performedBy: $userId,
            fromEmployeeId: $fromEmployeeId,
            toEmployeeId: $toEmployeeId,
            warehouseId: $warehouseId,
            condition: $condition,
            notes: $notes
        );
    }

    protected function take(CustodyHolding $holding, int $quantity): void
    {
        if ($quantity === $holding->quantity) {
            $holding->delete();

            return;
        }

        $holding->update(['quantity' => $holding->quantity - $quantity]);
    }

    /**
     * القطع المتطابقة في المكان والحالة تُجمع في سطر واحد، وما استلمه الموظف في تاريخ آخر يبقى سطراً مستقلاً
     */
    protected function place(
        Custody $custody,
        int $quantity,
        CustodyStatus $status,
        string $condition,
        ?int $employeeId = null,
        ?int $warehouseId = null,
        ?string $receivedDate = null,
        ?string $returnDate = null
    ): CustodyHolding {
        $holding = $custody->holdings()
            ->where('status', $status->value)
            ->where('condition', $condition)
            ->where('employee_id', $employeeId)
            ->where('warehouse_id', $warehouseId)
            ->where('received_date', $receivedDate)
            ->first();

        if ($holding !== null) {
            $holding->update([
                'quantity' => $holding->quantity + $quantity,
                'return_date' => $returnDate ?? $holding->return_date,
            ]);

            return $holding;
        }

        return CustodyHolding::create([
            'custody_id' => $custody->id,
            'status' => $status->value,
            'employee_id' => $employeeId,
            'warehouse_id' => $warehouseId,
            'condition' => $condition,
            'quantity' => $quantity,
            'received_date' => $receivedDate,
            'return_date' => $returnDate,
        ]);
    }

    /**
     * أول دخول للعهدة: كل كميتها في مخزن العهد
     */
    protected function openInStore(
        Custody $custody,
        int $quantity,
        string $condition,
        string $actionDate,
        int $userId,
        ?string $notes,
        ?int $warehouseId = null
    ): CustodyHolding {
        $holding = $this->place($custody, $quantity, CustodyStatus::Available, $condition);

        $this->recordLog(
            custody: $custody,
            action: CustodyLogAction::Created,
            quantity: $quantity,
            actionDate: $actionDate,
            performedBy: $userId,
            warehouseId: $warehouseId,
            condition: $condition,
            notes: $notes
        );

        return $holding;
    }

    protected function growInStore(Custody $custody, int $quantity, string $condition, string $actionDate, int $userId, ?string $notes): void
    {
        $this->place($custody, $quantity, CustodyStatus::Available, $condition);
        $custody->update(['quantity' => $custody->quantity + $quantity, 'updated_by' => $userId]);

        $this->recordLog(
            custody: $custody,
            action: CustodyLogAction::QuantityAdded,
            quantity: $quantity,
            actionDate: $actionDate,
            performedBy: $userId,
            condition: $condition,
            notes: $notes
        );
    }

    protected function shrinkInStore(Custody $custody, int $quantity, string $actionDate, int $userId, ?string $notes): void
    {
        $inStore = $custody->holdings()->where('status', CustodyStatus::Available->value)->get();
        $available = (int) $inStore->sum('quantity');

        if ($quantity > $available) {
            $minimum = $custody->quantity - $available;
            throw new RuntimeException("لا يمكن إنقاص الكمية عن {$minimum}؛ هذا العدد خرج من المخزن بحركات مسجلة.");
        }

        $remaining = $quantity;
        foreach ($inStore->reverse() as $holding) {
            if ($remaining === 0) {
                break;
            }

            $pieces = min($remaining, $holding->quantity);
            $this->take($holding, $pieces);
            $remaining -= $pieces;
        }

        $custody->update(['quantity' => $custody->quantity - $quantity, 'updated_by' => $userId]);

        $this->recordLog(
            custody: $custody,
            action: CustodyLogAction::QuantityReduced,
            quantity: $quantity,
            actionDate: $actionDate,
            performedBy: $userId,
            notes: $notes
        );
    }

    /**
     * إرجاع فعلي إلى مخزن البضاعة الذي صُرفت منه، من الموظف مباشرة أو من مخزن العهد
     */
    protected function returnToStock(Custody $custody, array $data, int $userId): void
    {
        if (! $custody->canReturnToWarehouse()) {
            throw new RuntimeException('لا يمكن إرجاع هذه العهدة للمخزن لأنها لم تُصرف من المخزن ولا ترتبط بصنف مخزني.');
        }

        $from = $this->holdingFor(
            $custody,
            $data,
            [CustodyStatus::Assigned, CustodyStatus::Available],
            'لا توجد كمية من العهدة يمكن إرجاعها لمخزن البضاعة.'
        );
        $quantity = $this->piecesFrom($from, $data);
        $warehouseId = ! empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : $custody->warehouse_id;

        if ($warehouseId === null) {
            throw new RuntimeException('يجب تحديد المخزن المستلم لإتمام عملية الإرجاع للمخزن.');
        }

        $this->stockMovementService->recordMovement(
            productId: (int) $custody->product_id,
            warehouseId: $warehouseId,
            productUnitId: (int) $custody->product_unit_id,
            movementType: 'in',
            quantity: (float) $quantity,
            unitCost: (float) $custody->estimated_value,
            reference: $custody,
            locationId: null,
            batchId: null,
            serialId: $custody->stock_serial_id ? (int) $custody->stock_serial_id : null,
            notes: $data['notes'] ?? "إرجاع عهدة ({$custody->code}) للمخزن",
            userId: $userId
        );

        if ($custody->stock_serial_id !== null) {
            StockSerial::whereKey($custody->stock_serial_id)->update([
                'status' => StockSerialStatus::IN_STOCK->value,
                'warehouse_id' => $warehouseId,
            ]);
        }

        $this->relocate(
            custody: $custody,
            from: $from,
            quantity: $quantity,
            status: CustodyStatus::ReturnedToWarehouse,
            action: CustodyLogAction::ReturnedToWarehouse,
            actionDate: $this->dateFrom($data),
            userId: $userId,
            condition: $data['condition'] ?? $from->condition->value,
            warehouseId: $warehouseId,
            notes: $data['notes'] ?? 'إرجاع العهدة إلى المخزن'
        );
    }

    protected function assertSerialFitsQuantity(?string $referenceNumber, int $quantity): void
    {
        if (filled($referenceNumber) && $quantity > 1) {
            throw new RuntimeException('الرقم التسلسلي يخص قطعة واحدة؛ لا يُسجَّل على عهدة كميتها أكثر من واحد.');
        }
    }

    protected function assertQuantityIsEditable(Custody $custody): void
    {
        if ($custody->isSinglePiece()) {
            throw new RuntimeException('هذه العهدة قطعة واحدة برقم تسلسلي؛ أضف القطعة الأخرى كعهدة برقمها.');
        }

        if ($custody->source_type === CustodySourceType::PurchaseIssue) {
            throw new RuntimeException('كمية هذه العهدة مأخوذة من إذن صرف مخزني؛ الزيادة تكون بإذن صرف جديد، والنقص بإرجاعها لمخزن البضاعة.');
        }
    }

    protected function dateFrom(array $data, string $key = 'action_date'): string
    {
        return ! empty($data[$key])
            ? Carbon::parse($data[$key])->toDateString()
            : Carbon::today()->toDateString();
    }

    protected function createIssueCustody(
        PurchaseIssue $issue,
        mixed $item,
        int $quantity,
        ?int $employeeId,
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
        $custody = Custody::create([
            'code' => $this->generateCustodyCode($actionDate),
            'category_id' => $categoryId,
            'item_name' => $itemName,
            'reference_number' => $referenceNumber,
            'quantity' => $quantity,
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

        $inStore = $this->openInStore(
            $custody,
            $quantity,
            $condition,
            $actionDate,
            $userId,
            $notes,
            $issue->warehouse_id ? (int) $issue->warehouse_id : null
        );

        if ($employeeId !== null) {
            $this->relocate(
                custody: $custody,
                from: $inStore,
                quantity: $quantity,
                status: CustodyStatus::Assigned,
                action: CustodyLogAction::Assigned,
                actionDate: $actionDate,
                userId: $userId,
                condition: $condition,
                toEmployeeId: $employeeId,
                notes: $notes
            );
        }

        return $custody;
    }

    protected function recordLog(
        Custody $custody,
        CustodyLogAction $action,
        int $quantity,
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
            'quantity' => $quantity,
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
