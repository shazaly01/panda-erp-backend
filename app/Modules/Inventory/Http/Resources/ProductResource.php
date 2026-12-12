<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * تحويل الكيان إلى مصفوفة JSON مُنسقة للواجهات
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isWeightSerial = $this->tracking_type === 'by_weight_serial';

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'category_name' => $this->whenLoaded('category', fn () => $this->category?->name),
            'name' => $this->name,
            'aliases' => $this->aliases,
            'sku' => $this->sku,
            'description' => $this->description,
            'image_url' => $this->relationLoaded('image') ? $this->image?->url : null,
            'image' => $this->whenLoaded('image', function () {
                if (! $this->image) {
                    return null;
                }

                return [
                    'id' => $this->image->id,
                    'name' => $this->image->name,
                    'url' => $this->image->url,
                    'file_size' => $this->image->file_size,
                    'extension' => $this->image->extension,
                ];
            }),
            'type' => $this->type,
            'inventory_policy' => $this->inventory_policy,
            'effective_inventory_policy' => $this->effectiveInventoryPolicy(),
            'tracking_type' => $this->tracking_type,
            'valuation_method' => $this->valuation_method,
            'cost_price' => $this->cost_price !== null ? (float) $this->cost_price : 0.0,
            'is_active' => (bool) $this->is_active,
            'can_be_sold' => (bool) ($this->can_be_sold ?? true),
            'can_be_purchased' => (bool) ($this->can_be_purchased ?? true),

            // الرصيد المخزني المتاح للمستودع المحدد
            'current_stock' => $this->when(
                isset($this->current_stock),
                fn () => (float) $this->current_stock,
                fn () => (float) ($this->stock ?? $this->product_stocks_sum_quantity ?? 0.0)
            ),
            'stock' => $this->when(
                isset($this->current_stock),
                fn () => (float) $this->current_stock,
                fn () => (float) ($this->stock ?? $this->product_stocks_sum_quantity ?? 0.0)
            ),

            // نفس عقد الكميات في PosProductResource؛ لا نغير الحقول القديمة أعلاه.
            // null لنطاق المخزن يعني جميع المخازن عند تحميل الكميات من الخدمة.
            'quantity_warehouse_id' => ($this->quantity_warehouse_id ?? null) !== null
                ? (int) $this->quantity_warehouse_id
                : null,

            // الغاز من دفتر المخزون. غياب الكمية المحملة ليس رصيداً يساوي صفراً.
            'gas_stock_kg' => $isWeightSerial && ($this->gas_stock_kg ?? null) !== null
                ? (float) $this->gas_stock_kg
                : null,
            'gas_reserved_kg' => $isWeightSerial && ($this->gas_reserved_kg ?? null) !== null
                ? (float) $this->gas_reserved_kg
                : null,
            'gas_available_kg' => $isWeightSerial && ($this->gas_available_kg ?? null) !== null
                ? (float) $this->gas_available_kg
                : null,

            // العدد وتصنيفه جاهزان من ProductService؛ لا نحسبهما من الغاز هنا.
            'cylinders_count' => $isWeightSerial && ($this->cylinders_count ?? null) !== null
                ? (int) $this->cylinders_count
                : null,
            'cylinders_by_status' => $isWeightSerial
                ? ($this->cylinders_by_status ?? null)
                : null,

            // الوحدات والأسعار والباركودات
            'units' => $this->whenLoaded('units', function () {
                $baseCost = $this->cost_price !== null ? (float) $this->cost_price : 0.0;

                return $this->units->map(function ($productUnit) use ($baseCost) {
                    $factor = (float) ($productUnit->conversion_factor ?? 1.0);
                    $unitCost = $baseCost * ($factor > 0 ? $factor : 1.0);

                    return [
                        'id' => $productUnit->id,
                        'unit_id' => $productUnit->unit_id,
                        'unit_name' => $productUnit->relationLoaded('unit') ? $productUnit->unit?->name : null,
                        'conversion_factor' => (float) $productUnit->conversion_factor,
                        'is_base_unit' => (bool) $productUnit->is_base_unit,
                        'is_purchase_unit' => (bool) $productUnit->is_purchase_unit,
                        'is_sale_unit' => (bool) $productUnit->is_sale_unit,
                        'prices' => $productUnit->relationLoaded('prices')
                            ? $productUnit->prices->map(function ($price) use ($unitCost) {
                                $salePrice = (float) $price->price;
                                $profitMargin = $price->profit_margin !== null
                                    ? (float) $price->profit_margin
                                    : ($salePrice > 0 && $unitCost > 0
                                        ? round((($salePrice - $unitCost) / $salePrice) * 100, 4)
                                        : null);

                                return [
                                    'id' => $price->id,
                                    'price_list_id' => $price->price_list_id,
                                    'price_list_name' => $price->relationLoaded('priceList') ? $price->priceList?->name : null,
                                    'price' => $salePrice,
                                    'profit_margin' => $profitMargin,
                                    'min_quantity' => (float) $price->min_quantity,
                                ];
                            })
                            : [],
                        'barcodes' => $productUnit->relationLoaded('barcodes')
                            ? $productUnit->barcodes->pluck('barcode')
                            : [],
                    ];
                });
            }),

            // قواعد إعادة الطلب المربوطة بالمستودعات
            'reorder_rules' => $this->whenLoaded('reorderRules', function () {
                return $this->reorderRules->map(function ($rule) {
                    return [
                        'id' => $rule->id,
                        'warehouse_id' => $rule->warehouse_id,
                        'warehouse_name' => $rule->relationLoaded('warehouse') ? $rule->warehouse?->name : null,
                        'min_quantity' => (float) $rule->min_quantity,
                        'max_quantity' => (float) $rule->max_quantity,
                        'reorder_quantity' => (float) $rule->reorder_quantity,
                        'is_active' => (bool) $rule->is_active,
                    ];
                });
            }),

            // بيانات قائمة المكونات الافتراضية (BOM) للصنف التجميعي
            'default_bom_id' => $this->whenLoaded('boms', function () {
                $defaultBom = $this->boms->firstWhere('is_default', true) ?? $this->boms->first();

                return $defaultBom?->id;
            }),
            'has_multiple_boms' => $this->whenLoaded('boms', fn () => $this->boms->count() > 1, false),
            'bom_items' => $this->whenLoaded('boms', function () {
                $defaultBom = $this->boms->firstWhere('is_default', true) ?? $this->boms->first();

                if (! $defaultBom || ! $defaultBom->relationLoaded('items')) {
                    return [];
                }

                return $defaultBom->items->map(function ($item) {
                    $rawMaterial = $item->relationLoaded('rawMaterial') ? $item->rawMaterial : null;
                    $productUnit = $item->relationLoaded('productUnit') ? $item->productUnit : null;

                    return [
                        'id' => $item->id,
                        'raw_material_id' => $item->raw_material_id,
                        'raw_material_name' => $rawMaterial?->name,
                        'raw_material_sku' => $rawMaterial?->sku,
                        'raw_material_cost_price' => $rawMaterial?->cost_price !== null
                            ? (float) $rawMaterial->cost_price
                            : 0.0,
                        'product_unit_id' => $item->product_unit_id,
                        'unit_name' => $productUnit && $productUnit->relationLoaded('unit')
                            ? $productUnit->unit?->name
                            : null,
                        'conversion_factor' => $productUnit?->conversion_factor !== null
                            ? (float) $productUnit->conversion_factor
                            : 1.0,
                        'quantity' => (float) $item->quantity,
                        'waste_percentage' => $item->waste_percentage !== null
                            ? (float) $item->waste_percentage
                            : 0.0,
                        'notes' => $item->notes,
                        'available_units' => ($rawMaterial && $rawMaterial->relationLoaded('units'))
                            ? $rawMaterial->units->map(fn ($u) => [
                                'id' => $u->id,
                                'unit_id' => $u->unit_id,
                                'unit_name' => $u->relationLoaded('unit') ? $u->unit?->name : null,
                                'conversion_factor' => (float) $u->conversion_factor,
                                'is_base_unit' => (bool) $u->is_base_unit,
                            ])->values()->all()
                            : [],
                    ];
                })->values();
            }),

            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
        ];
    }
}