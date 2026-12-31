<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use Illuminate\Support\Collection;

/**
 * تحويل بنود الفاتورة إلى سطور قابلة للحساب، باستعلام واحد لكل نوع مهما كثرت البنود
 */
class CartReader
{
    /**
     * @param array<int, array<string, mixed>> $items بنود بنفس مفاتيح الفاتورة، ومفاتيح المصفوفة تبقى أرقام السطور
     * @return array<int, CartLine>
     */
    public function read(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $productIds = array_values(array_unique(array_map(fn (array $item): int => (int) $item['product_id'], $items)));
        $categories = Product::withTrashed()->whereIn('id', $productIds)->pluck('category_id', 'id');
        $units = ProductUnit::query()->whereIn('product_id', $productIds)->orderByDesc('is_base_unit')->orderBy('id')->get()->groupBy('product_id');
        $parents = Category::withTrashed()->pluck('parent_id', 'id');

        $lines = [];
        foreach ($items as $index => $item) {
            $productId = (int) $item['product_id'];
            $unit = $this->resolveUnit($units->get($productId), ! empty($item['unit_id']) ? (int) $item['unit_id'] : null);
            $factor = (float) ($unit?->conversion_factor ?? 1);
            $quantity = (float) $item['quantity'];

            $lines[$index] = new CartLine(
                index: $index,
                productId: $productId,
                productUnitId: $unit?->id,
                categoryPath: $this->categoryPath($categories->get($productId), $parents),
                baseQuantity: round($quantity * ($factor > 0 ? $factor : 1.0), 6),
                gross: round($quantity * (float) $item['unit_price'], 2),
            );
        }

        return $lines;
    }

    /**
     * نفس قاعدة الفاتورة: unit_id قد يكون رقم ربط الوحدة بالصنف أو رقم الوحدة نفسها، وإلا فالوحدة الأساسية
     *
     * @param Collection<int, ProductUnit>|null $units
     */
    protected function resolveUnit(?Collection $units, ?int $unitId): ?ProductUnit
    {
        if ($units === null) {
            return null;
        }

        $match = $unitId !== null
            ? $units->sortBy('id')->first(fn (ProductUnit $unit): bool => $unit->id === $unitId || $unit->unit_id === $unitId)
            : null;

        return $match ?? $units->first();
    }

    /**
     * @param Collection<int, int|null> $parents
     * @return list<int>
     */
    protected function categoryPath(mixed $categoryId, Collection $parents): array
    {
        $path = [];

        while ($categoryId !== null && ! in_array((int) $categoryId, $path, true)) {
            $path[] = (int) $categoryId;
            $categoryId = $parents->get((int) $categoryId);
        }

        return array_reverse($path);
    }
}
