<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Bom;
use App\Modules\Inventory\Models\ProductUnit;
use Illuminate\Database\Eloquent\Builder;

/**
 * المرجع الوحيد لقراءة وصفة الصنف وتفكيكها إلى مكوناتها: تستخدمه المبيعات والمرتجعات ومتابعة الإنتاج
 */
class RecipeService
{
    public function activeBom(int $productId): ?Bom
    {
        return Bom::with(['items.rawMaterial', 'items.productUnit', 'productUnit'])
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();
    }

    /**
     * @return list<array{product_id: int, product_name: string, product_unit_id: int, quantity: float, base_quantity: float, unit_cost: float}>
     */
    public function decompose(Bom $bom, float $soldBaseQuantity): array
    {
        $bomOutputQty = (float) $bom->quantity > 0 ? (float) $bom->quantity : 1.0;
        $bomOutputUnitFactor = $bom->productUnit && (float) $bom->productUnit->conversion_factor > 0
            ? (float) $bom->productUnit->conversion_factor
            : 1.0;
        $bomBaseOutput = $bomOutputQty * $bomOutputUnitFactor;
        $multiplier = $soldBaseQuantity / $bomBaseOutput;

        $breakdown = [];

        foreach ($bom->items as $bomItem) {
            $rawMaterial = $bomItem->rawMaterial;
            if (! $rawMaterial) {
                continue;
            }

            $wasteFactor = 1.0 + ((float) $bomItem->waste_percentage / 100);
            $componentQty = (float) $bomItem->quantity * $wasteFactor * $multiplier;

            $rawProductUnit = $bomItem->productUnit
                ?? $this->resolveProductUnit((int) $rawMaterial->id, null);

            $rawUnitId = $rawProductUnit ? (int) $rawProductUnit->id : $this->resolveProductUnitId((int) $rawMaterial->id, null);
            $rawUnitFactor = $rawProductUnit && (float) $rawProductUnit->conversion_factor > 0
                ? (float) $rawProductUnit->conversion_factor
                : 1.0;

            $rawBaseCost = (float) $rawMaterial->cost_price;
            $rawUnitCost = round($rawBaseCost * $rawUnitFactor, 4);

            $breakdown[] = [
                'product_id' => (int) $rawMaterial->id,
                'product_name' => $rawMaterial->name,
                'product_unit_id' => $rawUnitId,
                'quantity' => round($componentQty, 6),
                'base_quantity' => round($componentQty * $rawUnitFactor, 6),
                'unit_cost' => $rawUnitCost,
            ];
        }

        return $breakdown;
    }

    /**
     * وحدة الصنف بمعرّف ربطها أو بمعرّف الوحدة العامة، وإلا وحدته الأساسية
     */
    public function resolveProductUnit(int $productId, ?int $unitId): ?ProductUnit
    {
        if ($unitId) {
            $productUnit = ProductUnit::where('product_id', $productId)
                ->where(function (Builder $builder) use ($unitId): void {
                    $builder->where('id', $unitId)
                        ->orWhere('unit_id', $unitId);
                })
                ->first();

            if ($productUnit) {
                return $productUnit;
            }
        }

        return ProductUnit::where('product_id', $productId)
            ->orderByDesc('is_base_unit')
            ->first();
    }

    public function resolveProductUnitId(int $productId, ?int $unitId): int
    {
        $productUnit = $this->resolveProductUnit($productId, $unitId);
        if ($productUnit) {
            return (int) $productUnit->id;
        }

        return $unitId ?? 1;
    }

    /**
     * تحويل كمية بوحدة ما إلى الوحدة الأساسية للصنف
     */
    public function toBaseQuantity(int $productId, ?int $unitId, float $quantity): float
    {
        $factor = (float) ($this->resolveProductUnit($productId, $unitId)?->conversion_factor ?? 1);

        return round($quantity * ($factor > 0 ? $factor : 1.0), 6);
    }
}
