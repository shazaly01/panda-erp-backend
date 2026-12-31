<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Services\RecipeService;
use App\Modules\Loyalty\Enums\DiscountType;
use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Enums\OfferType;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\OfferItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * أثر العرض قبل حفظه: كم يبقى من الربح، وأي صنف يُباع بأقل من تكلفته أو من سعره الأدنى.
 * تنبيه لا منع: قد يقصد المدير البيع بخسارة لجذب العملاء
 */
class OfferPreviewService
{
    /** أكثر الأصناف التي تُعرض، والأسوأ ربحاً أولاً */
    private const MAX_ROWS = 50;

    public function __construct(
        protected RecipeService $recipes
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function preview(Offer $offer): array
    {
        return $offer->type === OfferType::Price ? $this->pricePreview($offer) : $this->giftPreview($offer);
    }

    protected function pricePreview(Offer $offer): array
    {
        $rows = [];

        foreach ($offer->itemsWithRole(OfferItemRole::Target) as $item) {
            foreach ($this->units($item) as $unit) {
                $price = $this->price($unit);

                if ($price <= 0 || isset($rows[$unit->id])) {
                    continue;
                }

                $value = (float) $offer->discount_value * (float) $unit->conversion_factor / $item->factor();
                $after = match ($offer->discount_type) {
                    DiscountType::Percentage => $price * (1 - (float) $offer->discount_value / 100),
                    DiscountType::Amount     => $price - $value,
                    DiscountType::FixedPrice => min($price, $value),
                };

                $rows[$unit->id] = $this->row($unit, 1, $price, max(0.0, $after));
            }
        }

        usort($rows, fn (array $a, array $b): int => $a['margin'] <=> $b['margin']);

        return [
            'rows'    => array_slice($rows, 0, self::MAX_ROWS),
            'summary' => [
                'products'        => count($rows),
                'below_cost'      => count(array_filter($rows, fn (array $row): bool => $row['below_cost'])),
                'below_min_price' => count(array_filter($rows, fn (array $row): bool => $row['below_min_price'])),
                'no_effect'       => count(array_filter($rows, fn (array $row): bool => $row['price'] <= $row['price_after'])),
            ],
        ];
    }

    /**
     * مجموعة واحدة كاملة: ما يدفعه العميل، وتكلفة ما يخرج من المخزن معه الهدية.
     * شرط «أي صنف من تصنيف» يُحسب بأرخص أصنافه لأنه أقل ما قد يدفعه العميل
     */
    protected function giftPreview(Offer $offer): array
    {
        $rows = [];
        $paid = 0.0;
        $full = 0.0;
        $cost = 0.0;

        foreach ($offer->items as $item) {
            $unit = $this->units($item)->filter(fn (ProductUnit $u): bool => $this->price($u) > 0)->sortBy(fn (ProductUnit $u): float => $this->price($u))->first();

            if ($unit === null) {
                continue;
            }

            $isGift = $item->role === OfferItemRole::Gift;
            $price = $this->price($unit);
            $quantity = (float) $item->quantity;
            $row = $this->row($unit, $quantity, $price, $isGift ? 0.0 : $price);

            $rows[] = $row + ['role' => $item->role->value, 'title' => $item->title(), 'is_cheapest_of_many' => $item->product_id === null];
            $full += $price * $quantity;
            $paid += $isGift ? 0.0 : $price * $quantity;
            $cost += $row['cost'] * $quantity;
        }

        return [
            'rows'    => $rows,
            'summary' => [
                'customer_pays'    => round($paid, 2),
                'cost'             => round($cost, 2),
                'margin'           => round($paid - $cost, 2),
                'margin_percent'   => $paid > 0 ? round(($paid - $cost) / $paid * 100, 1) : 0.0,
                'discount_percent' => $full > 0 ? round(($full - $paid) / $full * 100, 1) : 0.0,
                'below_cost'       => $paid < $cost ? 1 : 0,
            ],
        ];
    }

    protected function row(ProductUnit $unit, float $quantity, float $price, float $after): array
    {
        $cost = $this->cost($unit);
        $minimum = (float) $unit->min_allowed_price;

        return [
            'product_id'      => $unit->product_id,
            'product_name'    => $unit->product?->name,
            'unit_name'       => $unit->unit?->name,
            'quantity'        => $quantity,
            'price'           => round($price, 2),
            'price_after'     => round($after, 2),
            'cost'            => round($cost, 2),
            'margin'          => round($after - $cost, 2),
            'below_cost'      => round($after - $cost, 2) < 0,
            'min_price'       => $minimum > 0 ? $minimum : null,
            'below_min_price' => $minimum > 0 && round($after, 2) < $minimum,
        ];
    }

    /**
     * وحدات البيع التي يشملها السطر
     *
     * @return Collection<int, ProductUnit>
     */
    protected function units(OfferItem $item): Collection
    {
        return ProductUnit::query()
            ->with(['product', 'unit', 'prices.priceList'])
            ->when($item->product_unit_id !== null, fn (Builder $q) => $q->whereKey($item->product_unit_id))
            ->whereHas('product', fn (Builder $q) => $q
                ->where('is_active', true)
                ->when($item->product_id !== null, fn (Builder $p) => $p->whereKey($item->product_id))
                ->when($item->category_id !== null, fn (Builder $p) => $p->whereIn('category_id', Category::getDescendantIds([$item->category_id]))))
            ->get()
            ->filter(fn (ProductUnit $unit): bool => $unit->is_sale_unit || $unit->is_base_unit)
            ->values();
    }

    /**
     * سعر القائمة الافتراضية، وإلا أول سعر مسجل: نفس قاعدة شاشة الفاتورة
     */
    protected function price(ProductUnit $unit): float
    {
        $default = $unit->prices->first(fn ($price): bool => (bool) $price->priceList?->is_default);

        return (float) (($default ?? $unit->prices->first())?->price ?? 0);
    }

    protected function cost(ProductUnit $unit): float
    {
        $factor = (float) $unit->conversion_factor > 0 ? (float) $unit->conversion_factor : 1.0;
        $product = $unit->product;

        if ($product instanceof Product && $product->deductsBomOnSale()) {
            $bom = $this->recipes->activeBom($product->id);

            if ($bom !== null && $bom->items->isNotEmpty()) {
                return array_sum(array_map(fn (array $c): float => $c['quantity'] * $c['unit_cost'], $this->recipes->decompose($bom, $factor)));
            }
        }

        return (float) $product?->cost_price * $factor;
    }
}
