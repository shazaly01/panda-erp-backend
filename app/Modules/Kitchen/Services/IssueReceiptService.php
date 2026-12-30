<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Services\RecipeService;
use App\Modules\Kitchen\Enums\MovementType;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Purchasing\Models\PurchaseIssue;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * استلام القسم لما صُرف له بإذن الصرف. المصروف نفسه يسجّله IssueCostingService على حساب القسم.
 */
class IssueReceiptService
{
    public function __construct(
        protected KitchenLedger $ledger,
        protected RecipeService $recipes
    ) {}

    /**
     * ما يُصرف لقسم يُحمَّل دائماً على مركز تكلفته
     */
    public function costCenterId(int|string|null $sectionId): ?int
    {
        return empty($sectionId) ? null : KitchenSection::withTrashed()->whereKey((int) $sectionId)->value('cost_center_id');
    }

    /**
     * قبل حركات المخزون: قفل القسم والتأكد أن المخزن فيه ما يُصرف
     */
    public function prepare(PurchaseIssue $issue): void
    {
        if ($issue->kitchen_section_id === null) {
            return;
        }

        $this->ledger->lock([$issue->kitchen_section_id]);
        $section = KitchenSection::withTrashed()->findOrFail($issue->kitchen_section_id);

        if ((! $section->is_active || $section->trashed()) && $this->recorded($issue)->isEmpty()) {
            throw ValidationException::withMessages(['kitchen_section_id' => ["القسم ({$section->name}) موقوف، اختر قسماً يعمل."]]);
        }

        $required = [];
        foreach ($issue->items as $item) {
            $required[$item->product_id] = ($required[$item->product_id] ?? 0.0)
                + $this->recipes->toBaseQuantity((int) $item->product_id, (int) $item->product_unit_id, (float) $item->quantity);
        }

        $available = ProductStock::query()
            ->where('warehouse_id', $issue->warehouse_id)
            ->whereIn('product_id', array_keys($required))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as total')
            ->pluck('total', 'product_id');

        $issue->loadMissing('items.product');
        foreach ($issue->items->unique('product_id') as $item) {
            $stock = (float) ($available[$item->product_id] ?? 0);

            if (round($stock - $required[$item->product_id], 4) < 0) {
                throw ValidationException::withMessages([
                    'items' => ["رصيد المخزن من ({$item->product?->name}) لا يكفي: الموجود {$stock} والمطلوب {$required[$item->product_id]} بالوحدة الأساسية."],
                ]);
            }
        }
    }

    /**
     * مطابقة عهدة القسم بحركات المخزون الفعلية للإذن. التعديل والإلغاء يصححان وردية الاستلام نفسها.
     */
    public function sync(PurchaseIssue $issue, ?int $userId): void
    {
        $recorded = $this->recorded($issue);

        if ($issue->kitchen_section_id === null && $recorded->isEmpty()) {
            return;
        }

        $this->ledger->lock(array_values(array_unique(array_filter([$issue->kitchen_section_id, ...$recorded->pluck('section_id')->all()]))));

        $desired = [];
        foreach ($issue->kitchen_section_id !== null ? $issue->stockMovements()->with('productUnit')->get() : [] as $movement) {
            $factor = (float) ($movement->productUnit?->conversion_factor ?? 1) ?: 1.0;
            $line = $desired[$issue->kitchen_section_id][$movement->product_id] ?? ['quantity' => 0.0, 'cost' => 0.0];
            $desired[$issue->kitchen_section_id][$movement->product_id] = [
                'quantity' => $line['quantity'] + (float) $movement->quantity * $factor,
                'cost'     => $line['cost'] + (float) $movement->quantity * (float) $movement->unit_cost,
            ];
        }

        $happenedAt = $issue->issue_date->copy()->setTimeFrom($issue->issued_at ?? now());

        foreach ($recorded->groupBy(['section_id', 'product_id']) as $sectionId => $products) {
            foreach ($products->keys() as $productId) {
                $desired[$sectionId][$productId] ??= ['quantity' => 0.0, 'cost' => 0.0];
            }
        }

        foreach ($desired as $sectionId => $products) {
            $previous = $recorded->where('section_id', $sectionId);
            $shift = $previous->isNotEmpty() ? $previous->last()->shift : $this->ledger->openShift($sectionId);

            foreach ($products as $productId => $line) {
                $rows = $previous->where('product_id', $productId);
                $unitCost = $line['quantity'] > 0 ? $line['cost'] / $line['quantity'] : (float) ($rows->last()?->unit_cost ?? 0);
                $delta = round($line['quantity'] - (float) $rows->sum('quantity'), 6);

                if ($rows->isNotEmpty()) {
                    KitchenMovement::query()->whereKey($rows->pluck('id'))->update(['unit_cost' => round($unitCost, 6), 'happened_at' => $happenedAt]);
                }

                if (abs($delta) >= KitchenLedger::EPSILON) {
                    $this->ledger->record($sectionId, $shift, $productId, MovementType::Issue, $delta, $unitCost, [
                        'reference_type' => $issue->getMorphClass(),
                        'reference_id'   => $issue->id,
                        'happened_at'    => $happenedAt,
                        'created_by'     => $userId,
                    ]);
                }
            }
        }
    }

    protected function recorded(PurchaseIssue $issue): Collection
    {
        return KitchenMovement::query()
            ->with('shift')
            ->where('reference_type', $issue->getMorphClass())
            ->where('reference_id', $issue->id)
            ->orderBy('id')
            ->get();
    }
}
