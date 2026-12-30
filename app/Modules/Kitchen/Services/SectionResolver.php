<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\BomItem;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenSectionItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * يحدد القسم الذي يحضّر الصنف: تحديد الصنف نفسه يسبق تصنيفه، والتصنيف الأقرب يسبق الأعلى،
 * وقسم مركز التكلفة نفسه يسبق أقسام المراكز الأخرى
 */
class SectionResolver
{
    /**
     * @param Collection<int, Product> $products
     * @return array<int, int> معرّف الصنف => معرّف القسم
     */
    public function map(Collection $products, ?int $costCenterId): array
    {
        $dishes = $products->filter(fn (Product $product): bool => $this->isPrepared($product));

        if ($dishes->isEmpty()) {
            return [];
        }

        $rules = KitchenSectionItem::query()
            ->join('kit_sections', 'kit_sections.id', '=', 'kit_section_items.section_id')
            ->whereNull('kit_sections.deleted_at')
            ->where('kit_sections.is_active', true)
            ->where('kit_section_items.role', KitchenSectionItem::ROLE_SELL)
            ->orderBy('kit_sections.id')
            ->toBase()
            ->get(['kit_section_items.section_id', 'kit_section_items.category_id', 'kit_section_items.product_id', 'kit_sections.cost_center_id']);

        if ($rules->isEmpty()) {
            return [];
        }

        [$own, $others] = $rules->partition(fn ($rule): bool => $costCenterId !== null && (int) $rule->cost_center_id === $costCenterId);
        $parents = Category::query()->pluck('parent_id', 'id')->all();
        $map = [];

        foreach ($dishes as $product) {
            $sectionId = $this->match($product, $own, $parents) ?? $this->match($product, $others, $parents);

            if ($sectionId !== null) {
                $map[(int) $product->id] = $sectionId;
            }
        }

        return $map;
    }

    /**
     * الأصناف التي يحضّرها القسم فعلاً
     *
     * @return Collection<int, Product>
     */
    public function dishes(KitchenSection $section): Collection
    {
        $rules = $section->items()->where('role', KitchenSectionItem::ROLE_SELL)->get();
        $categoryIds = $rules->pluck('category_id')->filter()->values()->all();

        $products = Product::query()
            ->whereIn('id', $rules->pluck('product_id')->filter()->all())
            ->when($categoryIds !== [], fn (Builder $q) => $q->orWhereIn('category_id', Category::getDescendantIds($categoryIds)))
            ->get();

        $map = $this->map($products, $section->cost_center_id);

        return $products->filter(fn (Product $product): bool => ($map[(int) $product->id] ?? null) === $section->id)->values();
    }

    /**
     * المواد الداخلة في وصفات القسم
     *
     * @return array<int, int>
     */
    public function materialIds(KitchenSection $section): array
    {
        return $this->recipeMaterialIds($this->dishes($section)->pluck('id')->all());
    }

    /**
     * المواد الداخلة في وصفات فعّالة، لأصناف محددة أو لكل الأصناف
     *
     * @param array<int, int>|null $dishIds
     * @return array<int, int>
     */
    public function recipeMaterialIds(?array $dishIds = null): array
    {
        return BomItem::query()
            ->whereHas('bom', fn (Builder $q) => $q->where('is_active', true)->when($dishIds !== null, fn (Builder $b) => $b->whereIn('product_id', $dishIds)))
            ->distinct()
            ->pluck('raw_material_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * الصنف الذي لا رصيد له بنفسه: يُحضَّر عند الطلب. الجاهز والمُنتَج مسبقاً يبقيان على المخزون.
     */
    public function isPrepared(Product $product): bool
    {
        return $product->deductsBomOnSale() || $product->skipsStockTracking();
    }

    protected function match(Product $product, Collection $rules, array $parents): ?int
    {
        $rule = $rules->first(fn ($rule): bool => (int) $rule->product_id === (int) $product->id);
        $categoryId = $product->category_id;
        $visited = [];

        while ($rule === null && $categoryId !== null && ! isset($visited[$categoryId])) {
            $visited[$categoryId] = true;
            $rule = $rules->first(fn ($rule): bool => (int) $rule->category_id === (int) $categoryId);
            $categoryId = $parents[$categoryId] ?? null;
        }

        return $rule !== null ? (int) $rule->section_id : null;
    }
}
