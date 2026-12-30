<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Kitchen\Models\KitchenSectionItem;

/**
 * عرض المواد بالوحدة التي يجرد بها المطبخ (الكيلو مثلاً) بدل الوحدة الأساسية
 */
class MaterialPresenter
{
    /**
     * @param array<int, int> $productIds
     * @return array<int, array{name: string, unit_id: ?int, unit_name: ?string, factor: float, units: list<array{id: int, name: ?string, factor: float}>}>
     */
    public function describe(array $productIds, ?int $sectionId = null): array
    {
        $productIds = array_values(array_unique($productIds));

        if ($productIds === []) {
            return [];
        }

        $countUnits = KitchenSectionItem::query()
            ->where('role', KitchenSectionItem::ROLE_COUNT)
            ->whereNotNull('product_unit_id')
            ->whereIn('product_id', $productIds)
            ->when($sectionId !== null, fn ($q) => $q->where('section_id', $sectionId))
            ->orderByDesc('id')
            ->pluck('product_unit_id', 'product_id');

        $described = [];
        foreach (Product::withTrashed()->with('units.unit')->whereIn('id', $productIds)->get() as $product) {
            $units = $product->units->sortByDesc('is_base_unit')->values();
            /** @var ProductUnit|null $unit */
            $unit = $units->firstWhere('id', $countUnits[$product->id] ?? null) ?? $units->first();

            $described[$product->id] = [
                'name'      => $product->name,
                'unit_id'   => $unit?->id,
                'unit_name' => $unit?->unit?->name,
                'factor'    => $this->factor($unit),
                'units'     => $units->map(fn (ProductUnit $u): array => ['id' => $u->id, 'name' => $u->unit?->name, 'factor' => $this->factor($u)])->all(),
            ];
        }

        return $described;
    }

    /**
     * @param array{factor: float}|null $material
     */
    public function quantity(?array $material, ?float $baseQuantity): ?float
    {
        return $baseQuantity === null ? null : round($baseQuantity / ($material['factor'] ?? 1.0), 3) + 0.0;
    }

    protected function factor(?ProductUnit $unit): float
    {
        return (float) ($unit?->conversion_factor ?? 1) ?: 1.0;
    }
}
