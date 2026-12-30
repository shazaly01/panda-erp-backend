<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\RecipeService;
use App\Modules\Inventory\Services\StockMovementService;
use App\Modules\Kitchen\Enums\MovementType;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * التالف والضيافة متابعة فقط. الإرجاع للمخزن وحده يعيد البضاعة ويخفّض مصروف القسم، لأن المادة عادت فعلاً.
 */
class SectionMovementService
{
    public function __construct(
        protected KitchenLedger $ledger,
        protected SectionResolver $resolver,
        protected RecipeService $recipes,
        protected StockMovementService $stock,
        protected JournalEntryService $journal,
        protected AccountMappingService $mappings
    ) {}

    /**
     * الصنف مادة خام، أو وجبة كاملة تُفكَّك إلى موادها (وجبة ضيافة أو وجبة احترقت)
     *
     * @param array{type: string, product_id: int, product_unit_id?: int|null, quantity: float|int|string, warehouse_id?: int|null, notes?: string|null} $data
     */
    public function create(KitchenSection $section, array $data, ?int $userId): KitchenMovement
    {
        return DB::transaction(function () use ($section, $data, $userId): KitchenMovement {
            $this->ledger->lock([$section->id]);

            $type = MovementType::from($data['type']);
            $product = Product::query()->findOrFail((int) $data['product_id']);
            $quantity = $this->recipes->toBaseQuantity($product->id, ! empty($data['product_unit_id']) ? (int) $data['product_unit_id'] : null, (float) $data['quantity']);
            $bom = $this->resolver->isPrepared($product) ? $this->recipes->activeBom($product->id) : null;

            if ($this->resolver->isPrepared($product) && ($bom === null || $type === MovementType::Return)) {
                throw ValidationException::withMessages(['product_id' => [
                    $type === MovementType::Return ? 'يُرجع للمخزن مواد خام فقط، لا وجبات.' : "الصنف ({$product->name}) بلا وصفة، فلا تُعرف مواده.",
                ]]);
            }

            $materials = $bom !== null ? [] : [$product->id => $quantity];
            foreach ($bom !== null ? $this->recipes->decompose($bom, $quantity) : [] as $component) {
                $materials[$component['product_id']] = ($materials[$component['product_id']] ?? 0.0) + $component['base_quantity'];
            }

            $shift = $this->ledger->openShift($section->id);
            $costs = $this->ledger->unitCosts($section->id, array_keys($materials));
            $first = null;

            foreach ($materials as $productId => $materialQuantity) {
                $movement = $this->ledger->record($section->id, $shift, $productId, $type, -$materialQuantity, $costs[$productId] ?? 0.0, [
                    'sold_product_id' => $bom !== null ? $product->id : null,
                    'sold_quantity'   => $bom !== null && $first === null ? $quantity : 0,
                    'notes'           => $data['notes'] ?? null,
                    'created_by'      => $userId,
                ]);
                $first ??= $movement;
                // سطور العملية الواحدة تشير إلى أولها، فتُعرض وتُحذف معاً
                $movement->update(['reference_type' => $first->getMorphClass(), 'reference_id' => $first->id]);
            }

            if ($type === MovementType::Return) {
                $this->returnToWarehouse($section, $first, (int) $data['warehouse_id'], $userId);
            }

            return $first;
        });
    }

    public function delete(KitchenMovement $movement): void
    {
        DB::transaction(function () use ($movement): void {
            $this->ledger->lock([$movement->section_id]);

            if (! in_array($movement->type, [MovementType::Waste, MovementType::Hospitality], true)) {
                throw ValidationException::withMessages(['movement' => ['يُحذف التالف والضيافة فقط. البيع والصرف يُعدَّلان من مستنديهما، والإرجاع يُصحَّح بإذن صرف جديد.']]);
            }

            $movement->load('shift');
            if ($movement->shift !== null && ! $movement->shift->isOpen()) {
                throw ValidationException::withMessages(['movement' => ['الوردية أُغلقت وجُردت، فلا تُحذف حركاتها.']]);
            }

            KitchenMovement::query()
                ->where('reference_type', $movement->getMorphClass())
                ->where('reference_id', $movement->reference_id)
                ->delete();
        });
    }

    protected function returnToWarehouse(KitchenSection $section, KitchenMovement $movement, int $warehouseId, ?int $userId): void
    {
        $warehouse = Warehouse::query()->findOrFail($warehouseId);
        $quantity = abs((float) $movement->quantity);
        $amount = round($quantity * (float) $movement->unit_cost, 2);
        $today = now()->toDateString();

        if ($amount <= 0) {
            throw ValidationException::withMessages(['product_id' => ['لا توجد تكلفة مسجلة للمادة، فلا يمكن خصمها من مصروف القسم.']]);
        }

        if (! FiscalYear::checkDate($today)) {
            throw ValidationException::withMessages(['type' => ["التاريخ {$today} لا يقع ضمن سنة مالية مفتوحة."]]);
        }

        $unit = $this->recipes->resolveProductUnit($movement->product_id, null);
        $factor = (float) ($unit?->conversion_factor ?? 1) ?: 1.0;
        $description = "إرجاع مواد من قسم ({$section->name}) إلى المخزن ({$warehouse->name})";

        $this->stock->recordMovement(
            productId: $movement->product_id,
            warehouseId: $warehouse->id,
            productUnitId: $this->recipes->resolveProductUnitId($movement->product_id, null),
            movementType: 'in',
            quantity: round($quantity / $factor, 6),
            unitCost: round((float) $movement->unit_cost * $factor, 4),
            reference: $movement,
            notes: $description,
            userId: $userId
        );

        $entry = $this->journal->postEntry($this->journal->createEntry(new JournalEntryDto(
            date: $today,
            details: [
                new JournalEntryDetailDto(
                    account_id: (int) ($warehouse->account_id ?? $this->mappings->getAccountId('inventory_asset')),
                    debit: $amount,
                    credit: 0.0,
                    description: $description
                ),
                new JournalEntryDetailDto(
                    account_id: $section->expense_account_id,
                    debit: 0.0,
                    credit: $amount,
                    cost_center_id: $section->cost_center_id,
                    description: $description
                ),
            ],
            description: $description,
            source: EntrySource::Inventory->value,
            reference_type: KitchenMovement::class,
            reference_id: $movement->id
        )));

        $movement->update(['warehouse_id' => $warehouse->id, 'journal_entry_id' => $entry->id]);
    }
}
