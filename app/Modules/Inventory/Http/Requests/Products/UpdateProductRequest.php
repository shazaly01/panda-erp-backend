<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests\Products;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مصرحاً له بتنفيذ هذا الطلب
     */
    public function authorize(): bool
    {
        $product = $this->route('product');

        return $product && ($this->user()->can('update', $product) ?? false);
    }

    /**
     * تطبيع القيم القادمة عبر multipart/form-data عند تحديث صورة الصنف
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['category_id', 'aliases', 'sku', 'description', 'cost_price'] as $nullableField) {
            if ($this->has($nullableField) && $this->input($nullableField) === '') {
                $normalized[$nullableField] = null;
            }
        }

        foreach (['is_active', 'can_be_sold', 'can_be_purchased', 'remove_image'] as $boolField) {
            if ($this->has($boolField) && is_string($this->input($boolField))) {
                $boolVal = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolVal !== null) {
                    $normalized[$boolField] = $boolVal;
                }
            }
        }

        foreach (['reorder_rules', 'bom_items'] as $arrayField) {
            if ($this->has($arrayField) && $this->input($arrayField) === '') {
                $normalized[$arrayField] = [];
            }
        }

        if ($this->has('units') && is_array($this->input('units'))) {
            $units = $this->input('units');
            foreach ($units as $uIdx => $unit) {
                if (! is_array($unit)) {
                    continue;
                }

                foreach (['is_base_unit', 'is_purchase_unit', 'is_sale_unit'] as $unitBool) {
                    if (array_key_exists($unitBool, $unit) && is_string($unit[$unitBool])) {
                        $boolVal = filter_var($unit[$unitBool], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                        if ($boolVal !== null) {
                            $units[$uIdx][$unitBool] = $boolVal;
                        }
                    }
                }

                if (array_key_exists('prices', $unit)) {
                    if ($unit['prices'] === '') {
                        $units[$uIdx]['prices'] = [];
                    } elseif (is_array($unit['prices'])) {
                        foreach ($unit['prices'] as $pIdx => $price) {
                            if (! is_array($price)) {
                                continue;
                            }
                            foreach (['profit_margin', 'min_quantity'] as $nullablePriceField) {
                                if (array_key_exists($nullablePriceField, $price) && $price[$nullablePriceField] === '') {
                                    $units[$uIdx]['prices'][$pIdx][$nullablePriceField] = null;
                                }
                            }
                        }
                    }
                }

                if (array_key_exists('barcodes', $unit) && $unit['barcodes'] === '') {
                    $units[$uIdx]['barcodes'] = [];
                }
            }

            $normalized['units'] = $units;
        }

        $effectiveRules = $normalized['reorder_rules'] ?? $this->input('reorder_rules');
        if (is_array($effectiveRules)) {
            foreach ($effectiveRules as $rIdx => $rule) {
                if (is_array($rule) && array_key_exists('is_active', $rule) && is_string($rule['is_active'])) {
                    $boolVal = filter_var($rule['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($boolVal !== null) {
                        $effectiveRules[$rIdx]['is_active'] = $boolVal;
                    }
                }
            }
            $normalized['reorder_rules'] = $effectiveRules;
        }

        $effectiveBom = $normalized['bom_items'] ?? $this->input('bom_items');
        if (is_array($effectiveBom)) {
            foreach ($effectiveBom as $bIdx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                foreach (['waste_percentage', 'notes'] as $nullableBomField) {
                    if (array_key_exists($nullableBomField, $item) && $item[$nullableBomField] === '') {
                        $effectiveBom[$bIdx][$nullableBomField] = null;
                    }
                }
            }
            $normalized['bom_items'] = $effectiveBom;
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * قواعد التحقق المطبقة على طلب تحديث المنتج
     */
    public function rules(): array
    {
        $product = $this->route('product');
        $productId = is_object($product) ? $product->id : $product;

        return [
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('inventory_categories', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'aliases' => ['nullable', 'string', 'max:1000'],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('inventory_products', 'sku')
                    ->ignore($productId)
                    ->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'description' => ['nullable', 'string'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:1024'],
            'remove_image' => ['sometimes', 'boolean'],
            'type' => [
                'sometimes',
                'required',
                'string',
                Rule::in(Product::TYPES),
            ],
            'inventory_policy' => [
                'sometimes',
                'required',
                'string',
                Rule::in(Product::INVENTORY_POLICIES),
            ],
            'tracking_type' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['none', 'by_batch', 'by_serial', 'by_weight_serial']),
            ],
            'valuation_method' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['avco', 'fifo', 'standard']),
            ],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'can_be_sold' => ['sometimes', 'boolean'],
            'can_be_purchased' => ['sometimes', 'boolean'],

            // قواعد التحقق للوحدات المربوطة
            'units' => ['sometimes', 'required', 'array', 'min:1'],
            'units.*.unit_id' => [
                'required_with:units',
                'integer',
                Rule::exists('inventory_units', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'units.*.conversion_factor' => ['required_with:units', 'numeric', 'gt:0'],
            'units.*.is_base_unit' => ['required_with:units', 'boolean'],
            'units.*.is_purchase_unit' => ['sometimes', 'boolean'],
            'units.*.is_sale_unit' => ['sometimes', 'boolean'],

            // قواعد التحقق للأسعار المرتبطة بالوحدات
            'units.*.prices' => ['nullable', 'array'],
            'units.*.prices.*.price_list_id' => [
                'required_with:units.*.prices',
                'integer',
                Rule::exists('inventory_price_lists', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'units.*.prices.*.price' => ['required_with:units.*.prices', 'numeric', 'min:0'],
            'units.*.prices.*.profit_margin' => ['nullable', 'numeric', 'min:-9999.9999', 'lt:100'],
            'units.*.prices.*.min_quantity' => ['nullable', 'numeric', 'min:0'],

            // قواعد التحقق للباركودات المرتبطة بالوحدات
            'units.*.barcodes' => ['nullable', 'array'],
            'units.*.barcodes.*' => [
                'nullable',
                'string',
                'max:100',
                'distinct',
                Rule::unique('inventory_product_barcodes', 'barcode')
                    ->where(fn ($q) => $q->whereNull('deleted_at'))
                    ->whereNotIn('product_unit_id', function ($query) use ($productId) {
                        $query->select('id')
                            ->from('inventory_product_units')
                            ->where('product_id', $productId);
                    }),
            ],

            // قواعد التحقق لقواعد إعادة الطلب المربوطة بالمستودعات
            'reorder_rules' => ['nullable', 'array'],
            'reorder_rules.*.warehouse_id' => [
                'required_with:reorder_rules',
                'integer',
                'distinct',
                Rule::exists('inventory_warehouses', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'reorder_rules.*.min_quantity' => ['required_with:reorder_rules', 'numeric', 'min:0'],
            'reorder_rules.*.max_quantity' => ['required_with:reorder_rules', 'numeric', 'gte:reorder_rules.*.min_quantity'],
            'reorder_rules.*.reorder_quantity' => ['required_with:reorder_rules', 'numeric', 'min:0'],
            'reorder_rules.*.is_active' => ['sometimes', 'boolean'],

            // قواعد التحقق لمكونات قائمة التجميع الافتراضية (BOM) للأصناف التجميعية
            'bom_items' => ['nullable', 'array'],
            'bom_items.*.raw_material_id' => [
                'required_with:bom_items',
                'integer',
                'distinct',
                Rule::exists('inventory_products', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'bom_items.*.product_unit_id' => [
                'required_with:bom_items',
                'integer',
                Rule::exists('inventory_product_units', 'id')->whereNull('deleted_at'),
            ],
            'bom_items.*.quantity' => ['required_with:bom_items', 'numeric', 'gt:0'],
            'bom_items.*.waste_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'bom_items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * مصفوفة الرسائل المخصصة للتحقق
     */
    public function messages(): array
    {
        return [
            'category_id.exists' => 'التصنيف المحدد غير موجود.',
            'name.required' => 'اسم المنتج مطلوب.',
            'sku.unique' => 'رمز SKU مستخدم من قبل.',
            'image.image' => 'الملف المرفوع يجب أن يكون صورة صالحة.',
            'image.mimes' => 'صيغة الصورة غير مدعومة. الصيغ المسموحة: JPG, PNG, WEBP.',
            'image.max' => 'حجم صورة الصنف يجب ألا يتجاوز 1 ميجابايت.',
            'remove_image.boolean' => 'حقل إزالة الصورة يجب أن يكون قيمة منطقية.',
            'type.in' => 'نوع المنتج المحدد غير صالح.',
            'inventory_policy.in' => 'سياسة المخزون غير صالحة.',
            'tracking_type.in' => 'سياسة التتبع يجب أن تكون (none, by_batch, by_serial, by_weight_serial).',
            'valuation_method.in' => 'طريقة التقييم غير صالحة.',
            'can_be_sold.boolean' => 'حقل إتاحة البيع يجب أن يكون قيمة منطقية.',
            'can_be_purchased.boolean' => 'حقل إتاحة الشراء يجب أن يكون قيمة منطقية.',
            'units.required' => 'يجب إضافة وحدة قياس واحدة على الأقل للمنتج.',
            'units.min' => 'يجب إضافة وحدة قياس واحدة على الأقل للمنتج.',
            'units.*.unit_id.exists' => 'وحدة القياس المحددة غير موجودة.',
            'units.*.conversion_factor.gt' => 'معامل التحويل يجب أن يكون أكبر من الصفر.',
            'units.*.prices.*.profit_margin.numeric' => 'نسبة هامش الربح يجب أن تكون رقماً صالحاً.',
            'units.*.prices.*.profit_margin.lt' => 'نسبة هامش الربح يجب أن تكون أقل من 100%.',
            'units.*.barcodes.*.unique' => 'الباركود محجوز مسبقاً لمنتج آخر.',
            'reorder_rules.*.warehouse_id.required_with' => 'المستودع مطلوب لقاعدة إعادة الطلب.',
            'reorder_rules.*.warehouse_id.exists' => 'المستودع المحدد لقاعدة إعادة الطلب غير موجود.',
            'reorder_rules.*.warehouse_id.distinct' => 'لا يمكن تكرار المستودع نفسه أكثر من مرة في قواعد إعادة الطلب.',
            'reorder_rules.*.min_quantity.required_with' => 'الحد الأدنى (حد الأمان) مطلوب.',
            'reorder_rules.*.max_quantity.gte' => 'الحد الأقصى يجب أن يكون أكبر من أو يساوي الحد الأدنى (حد الأمان).',
            'reorder_rules.*.reorder_quantity.required_with' => 'الكمية الموصى بشرائها مطلوبة.',
            'bom_items.required_if' => 'يجب إضافة مادة خام واحدة على الأقل للصنف التجميعي (BOM).',
            'bom_items.*.raw_material_id.required_with' => 'المادة الخام / المكوّن مطلوب لكل سطر تجميع.',
            'bom_items.*.raw_material_id.exists' => 'المادة الخام المحددة غير موجودة.',
            'bom_items.*.raw_material_id.distinct' => 'لا يمكن تكرار المادة الخام نفسها أكثر من مرة في قائمة التجميع.',
            'bom_items.*.product_unit_id.required_with' => 'وحدة قياس المادة الخام مطلوبة.',
            'bom_items.*.product_unit_id.exists' => 'وحدة قياس المادة الخام المحددة غير موجودة.',
            'bom_items.*.quantity.required_with' => 'كمية المادة الخام مطلوبة.',
            'bom_items.*.quantity.gt' => 'كمية المادة الخام يجب أن تكون أكبر من الصفر.',
            'bom_items.*.waste_percentage.max' => 'نسبة الهالك لا يمكن أن تتجاوز 100%.',
        ];
    }

    /**
     * قيود تحقق إضافية متقدمة على مستوى الوحدات ومكونات التجميع
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->has('units')) {
                $units = $this->input('units', []);
                if (is_array($units)) {
                    $baseUnits = array_filter($units, fn ($unit) => !empty($unit['is_base_unit']));

                    if (count($baseUnits) !== 1) {
                        $validator->errors()->add('units', 'يجب تحديد وحدة أساسية واحدة فقط للصنف.');
                        return;
                    }

                    $baseUnit = reset($baseUnits);
                    if (isset($baseUnit['conversion_factor']) && (float) $baseUnit['conversion_factor'] !== 1.0) {
                        $validator->errors()->add('units', 'معامل التحويل للوحدة الأساسية يجب أن يكون مساوياً لـ 1.');
                    }
                }
            }

            $product = $this->route('product');
            $productId = is_object($product) ? (int) $product->id : (int) $product;
            $effectiveType = (string) ($this->input('type') ?? ($product?->type ?? Product::TYPE_STORABLE));
            $effectivePolicy = $effectiveType === Product::TYPE_SERVICE
                ? Product::POLICY_NO_STOCK_DEDUCTION
                : (string) ($this->input('inventory_policy') ?? ($product?->inventory_policy ?? Product::POLICY_DIRECT_DEDUCTION));

            if ($effectivePolicy === Product::POLICY_AUTO_DEDUCT_BOM && $effectiveType !== Product::TYPE_COMPOSITE) {
                $validator->errors()->add(
                    'inventory_policy',
                    'سياسة خصم مكونات الوصفة تلقائياً (BOM) متاحة فقط للأصناف المُحضّرة / التجميعية (composite).'
                );
                return;
            }

            $bomItems = $this->input('bom_items', []);
            if ($effectivePolicy === Product::POLICY_AUTO_DEDUCT_BOM) {
                $hasSubmittedBom = $this->has('bom_items');
                $hasExistingActiveBom = is_object($product)
                    ? $product->boms()->where('is_active', true)->whereHas('items')->exists()
                    : false;

                if ($hasSubmittedBom && (! is_array($bomItems) || count($bomItems) < 1)) {
                    $validator->errors()->add(
                        'bom_items',
                        'يجب إضافة مادة خام واحدة على الأقل عند اختيار سياسة خصم مكونات الوصفة تلقائياً (BOM).'
                    );
                    return;
                }

                if (! $hasSubmittedBom && ! $hasExistingActiveBom) {
                    $validator->errors()->add(
                        'bom_items',
                        'يجب إضافة مادة خام واحدة على الأقل عند اختيار سياسة خصم مكونات الوصفة تلقائياً (BOM).'
                    );
                    return;
                }
            }

            if ($effectiveType === Product::TYPE_COMPOSITE && is_array($bomItems) && count($bomItems) > 0) {
                foreach ($bomItems as $index => $item) {
                    if (! empty($item['raw_material_id'])) {
                        if ((int) $item['raw_material_id'] === $productId) {
                            $validator->errors()->add(
                                "bom_items.{$index}.raw_material_id",
                                'لا يمكن إضافة الصنف نفسه كمادة خام ضمن مكوناته.'
                            );
                        }

                        if (! empty($item['product_unit_id'])) {
                            $unitBelongsToProduct = ProductUnit::query()
                                ->where('id', (int) $item['product_unit_id'])
                                ->where('product_id', (int) $item['raw_material_id'])
                                ->exists();

                            if (! $unitBelongsToProduct) {
                                $validator->errors()->add(
                                    "bom_items.{$index}.product_unit_id",
                                    'وحدة القياس المختارة لا تتبع للمادة الخام المحددة في هذا السطر.'
                                );
                            }
                        }
                    }
                }
            }
        });
    }
}