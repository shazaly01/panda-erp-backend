<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Services;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\User;
use App\Modules\Inventory\Enums\StockSerialStatus;
use App\Modules\Inventory\Models\Bom;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductBarcode;
use App\Modules\Inventory\Models\ProductPrice;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\StockSerial;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

class ProductService
{
    public function __construct(
        protected DocumentService $documentService
    ) {}

    /**
     * إنشاء صنف جديد مع الوحدات والأسعار والباركودات وقواعد إعادة الطلب ومكونات التجميع والصورة
     */
    public function createProduct(array $data, ?UploadedFile $image = null, ?int $userId = null): Product
    {
        return DB::transaction(function () use ($data, $image, $userId): Product {
            $type = $data['type'];
            $inventoryPolicy = $type === Product::TYPE_SERVICE
                ? Product::POLICY_NO_STOCK_DEDUCTION
                : $data['inventory_policy'];

            $product = Product::create([
                'category_id' => $data['category_id'] ?? null,
                'name' => $data['name'],
                'aliases' => $data['aliases'] ?? null,
                'sku' => $data['sku'] ?? null,
                'description' => $data['description'] ?? null,
                'type' => $type,
                'inventory_policy' => $inventoryPolicy,
                'tracking_type' => $data['tracking_type'],
                'valuation_method' => $data['valuation_method'],
                'cost_price' => $data['cost_price'] ?? 0.0000,
                'is_active' => $data['is_active'] ?? true,
                'can_be_sold' => array_key_exists('can_be_sold', $data)
                    ? (bool) $data['can_be_sold']
                    : ($type !== 'raw_material'),
                'can_be_purchased' => array_key_exists('can_be_purchased', $data)
                    ? (bool) $data['can_be_purchased']
                    : ($type !== 'composite'),
            ]);

            if (! empty($data['units'])) {
                $this->saveProductUnits($product, $data['units']);
            }

            if (! empty($data['reorder_rules'])) {
                $this->saveReorderRules($product, $data['reorder_rules']);
            }

            if ($type === 'composite' && ! empty($data['bom_items'])) {
                $this->syncDefaultBom($product, $data['bom_items']);
            }

            $imageFile = $image ?? ($data['image'] ?? null);
            $actorId = $userId ?? (isset($data['user_id']) ? (int) $data['user_id'] : null);
            $this->syncProductImage($product, $imageFile, false, $actorId);

            return $product->load([
                'category',
                'image',
                'units.unit',
                'units.prices.priceList',
                'units.barcodes',
                'reorderRules.warehouse',
                'boms.items.rawMaterial.units.unit',
                'boms.items.productUnit.unit',
            ]);
        });
    }

    /**
     * تحديث صنف قائم مع مزامنة ذكية للوحدات والأسعار ومكونات التجميع والصورة
     */
    public function updateProduct(
        Product $product,
        array $data,
        ?UploadedFile $image = null,
        ?int $userId = null
    ): Product {
        return DB::transaction(function () use ($product, $data, $image, $userId): Product {
            // 1. تحديث بيانات الصنف الأساسية مع السماح بتفريغ الحقول الاختيارية إلى null
            $effectiveType = $data['type'] ?? $product->type;
            $effectivePolicy = $effectiveType === Product::TYPE_SERVICE
                ? Product::POLICY_NO_STOCK_DEDUCTION
                : ($data['inventory_policy'] ?? $product->inventory_policy);

            $product->update([
                'category_id' => array_key_exists('category_id', $data) ? $data['category_id'] : $product->category_id,
                'name' => $data['name'] ?? $product->name,
                'aliases' => array_key_exists('aliases', $data) ? $data['aliases'] : $product->aliases,
                'sku' => array_key_exists('sku', $data) ? $data['sku'] : $product->sku,
                'description' => array_key_exists('description', $data) ? $data['description'] : $product->description,
                'type' => $effectiveType,
                'inventory_policy' => $effectivePolicy,
                'tracking_type' => $data['tracking_type'] ?? $product->tracking_type,
                'valuation_method' => $data['valuation_method'] ?? $product->valuation_method,
                'cost_price' => array_key_exists('cost_price', $data)
                    ? ($data['cost_price'] ?? 0.0000)
                    : $product->cost_price,
                'is_active' => array_key_exists('is_active', $data) && $data['is_active'] !== null
                    ? (bool) $data['is_active']
                    : $product->is_active,
                'can_be_sold' => array_key_exists('can_be_sold', $data) && $data['can_be_sold'] !== null
                    ? (bool) $data['can_be_sold']
                    : $product->can_be_sold,
                'can_be_purchased' => array_key_exists('can_be_purchased', $data) && $data['can_be_purchased'] !== null
                    ? (bool) $data['can_be_purchased']
                    : $product->can_be_purchased,
            ]);

            // 2. مزامنة الوحدات القائمة وتحديثها في مكانها دون حذف عشوائي
            if (isset($data['units'])) {
                $this->syncProductUnits($product, $data['units']);
            }

            // 3. تحديث قواعد إعادة الطلب
            if (isset($data['reorder_rules'])) {
                $product->reorderRules()->withTrashed()->forceDelete();
                $this->saveReorderRules($product, $data['reorder_rules']);
            }

            // 4. مزامنة قائمة المكونات الافتراضية (BOM) إذا كان الصنف تجميعياً
            if ($effectiveType === Product::TYPE_COMPOSITE) {
                if (! empty($data['bom_items'])) {
                    $this->syncDefaultBom($product, $data['bom_items']);
                } elseif (array_key_exists('bom_items', $data) && $effectivePolicy !== Product::POLICY_NO_STOCK_DEDUCTION) {
                    $defaultBom = $product->boms()->where('is_default', true)->first();
                    if ($defaultBom) {
                        $defaultBom->items()->withTrashed()->forceDelete();
                        $defaultBom->update(['is_active' => false]);
                    }
                }
            } else {
                $product->boms()->where('is_default', true)->update(['is_active' => false]);
            }

            // 5. مزامنة صورة الصنف (استبدال أو حذف نهائي من القرص عند الطلب)
            $imageFile = $image ?? ($data['image'] ?? null);
            $removeImage = (bool) ($data['remove_image'] ?? false);
            $actorId = $userId ?? (isset($data['user_id']) ? (int) $data['user_id'] : null);
            $this->syncProductImage($product, $imageFile, $removeImage, $actorId);

            return $product->fresh([
                'category',
                'image',
                'units.unit',
                'units.prices.priceList',
                'units.barcodes',
                'reorderRules.warehouse',
                'boms.items.rawMaterial.units.unit',
                'boms.items.productUnit.unit',
            ]);
        });
    }

    /**
     * حذف صنف محدد مع علاقاته الفرعية وصورته المؤرشفة
     */
    public function deleteProduct(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $this->deleteProductDocuments($product);
            $this->forceDeleteProductRelations($product);
            $product->delete();
        });
    }

    /**
     * مزامنة صورة الصنف مع محرك الأرشفة المركزي (رفع جديد أو حذف القديم من القرص)
     */
    protected function syncProductImage(
        Product $product,
        ?UploadedFile $image,
        bool $removeImage = false,
        ?int $userId = null
    ): void {
        if (! ($image instanceof UploadedFile) && ! $removeImage) {
            return;
        }

        $existingImages = Document::withTrashed()
            ->where('documentable_type', Product::class)
            ->where('documentable_id', $product->id)
            ->where('document_type', DocumentType::PRODUCT_IMAGE->value)
            ->get();

        foreach ($existingImages as $existingImage) {
            $this->documentService->forceDeleteDocument($existingImage);
        }

        if ($image instanceof UploadedFile) {
            $resolvedUserId = $userId
                ?? (auth()->id() ? (int) auth()->id() : null)
                ?? (int) User::query()->value('id');

            $this->documentService->uploadDocument(
                $image,
                $product->name,
                DocumentType::PRODUCT_IMAGE,
                'product',
                (int) $product->id,
                $resolvedUserId
            );
        }
    }

    /**
     * الحذف النهائي لكافة الصور والمستندات المرتبطة بالصنف عند حذفه
     */
    protected function deleteProductDocuments(Product $product): void
    {
        $documents = Document::withTrashed()
            ->where('documentable_type', Product::class)
            ->where('documentable_id', $product->id)
            ->get();

        foreach ($documents as $document) {
            $this->documentService->forceDeleteDocument($document);
        }
    }

    /**
     * إنشاء أو تحديث قائمة المكونات الافتراضية (is_default = true) للصنف التجميعي
     */
    protected function syncDefaultBom(Product $product, array $bomItemsData): void
    {
        $baseProductUnit = $product->units()->where('is_base_unit', true)->first()
            ?? $product->units()->first();

        /** @var Bom|null $defaultBom */
        $defaultBom = $product->boms()->where('is_default', true)->first()
            ?? $product->boms()->first();

        if ($defaultBom) {
            $defaultBom->update([
                'product_unit_id' => $baseProductUnit?->id,
                'name' => 'قائمة مكونات: ' . $product->name,
                'is_default' => true,
                'is_active' => true,
            ]);
        } else {
            $defaultBom = $product->boms()->create([
                'product_unit_id' => $baseProductUnit?->id,
                'code' => 'BOM-PRD-' . $product->id,
                'name' => 'قائمة مكونات: ' . $product->name,
                'quantity' => 1.0000,
                'is_default' => true,
                'is_active' => true,
            ]);
        }

        $defaultBom->items()->withTrashed()->forceDelete();

        $uniqueItems = collect($bomItemsData)->unique('raw_material_id')->values();

        foreach ($uniqueItems as $itemData) {
            $defaultBom->items()->create([
                'raw_material_id' => (int) $itemData['raw_material_id'],
                'product_unit_id' => (int) $itemData['product_unit_id'],
                'quantity' => $itemData['quantity'],
                'waste_percentage' => $itemData['waste_percentage'] ?? 0.00,
                'notes' => $itemData['notes'] ?? null,
            ]);
        }
    }

    /**
     * مزامنة الوحدات وتحديثها بدقة (تعديل القائم وإنشاء الجديد وحذف المستبعد غير المرتبط)
     */
    protected function syncProductUnits(Product $product, array $unitsData): void
    {
        $uniqueSubmitted = collect($unitsData)->unique('unit_id')->values();
        $submittedUnitIds = $uniqueSubmitted->pluck('unit_id')->map(fn ($id) => (int) $id)->all();

        /** @var \Illuminate\Database\Eloquent\Collection<int, ProductUnit> $existingProductUnits */
        $existingProductUnits = $product->units()->get()->keyBy('unit_id');

        // حذف الوحدات التي استبعدها المستخدم من النموذج بشرط عدم ارتباطها بحركات
        foreach ($existingProductUnits as $unitId => $existingUnit) {
            if (! in_array((int) $unitId, $submittedUnitIds, true)) {
                $existingUnit->barcodes()->withTrashed()->forceDelete();
                $existingUnit->prices()->withTrashed()->forceDelete();
                $existingUnit->delete();
            }
        }

        // تحديث الوحدات القائمة أو إنشاء وحدات جديدة
        foreach ($uniqueSubmitted as $unitData) {
            $unitId = (int) $unitData['unit_id'];

            /** @var ProductUnit|null $productUnit */
            $productUnit = $existingProductUnits->get($unitId);

            if ($productUnit) {
                // تحديث الوحدة القائمة في مكانها للحفاظ على معرّفها وعلاقاتها في سندات الاستلام
                $productUnit->update([
                    'conversion_factor' => $unitData['conversion_factor'],
                    'is_base_unit' => $unitData['is_base_unit'],
                    'is_purchase_unit' => $unitData['is_purchase_unit'] ?? false,
                    'is_sale_unit' => $unitData['is_sale_unit'] ?? false,
                ]);
            } else {
                // إنشاء وحدة جديدة لم تكن مسجلة مسبقاً للصنف
                $productUnit = $product->units()->create([
                    'unit_id' => $unitId,
                    'conversion_factor' => $unitData['conversion_factor'],
                    'is_base_unit' => $unitData['is_base_unit'],
                    'is_purchase_unit' => $unitData['is_purchase_unit'] ?? false,
                    'is_sale_unit' => $unitData['is_sale_unit'] ?? false,
                ]);
            }

            // مزامنة الأسعار التابعة للوحدة في مكانها لتجنب تعارض الفهرس الفريد مع السجلات المحذوفة منطقياً
            if (isset($unitData['prices'])) {
                $uniquePrices = collect($unitData['prices'])
                    ->filter(fn ($p) => ! empty($p['price_list_id']))
                    ->unique('price_list_id')
                    ->values();

                $submittedPriceListIds = $uniquePrices
                    ->pluck('price_list_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $deletePricesQuery = $productUnit->prices()->withTrashed();
                if ($submittedPriceListIds !== []) {
                    $deletePricesQuery->whereNotIn('price_list_id', $submittedPriceListIds);
                }
                $deletePricesQuery->forceDelete();

                foreach ($uniquePrices as $priceData) {
                    $priceListId = (int) $priceData['price_list_id'];

                    /** @var ProductPrice|null $existingPrice */
                    $existingPrice = ProductPrice::withTrashed()
                        ->where('product_id', $product->id)
                        ->where('product_unit_id', $productUnit->id)
                        ->where('price_list_id', $priceListId)
                        ->first();

                    if ($existingPrice) {
                        if ($existingPrice->trashed()) {
                            $existingPrice->restore();
                        }
                        $existingPrice->update([
                            'price' => $priceData['price'],
                            'profit_margin' => array_key_exists('profit_margin', $priceData)
                                ? $priceData['profit_margin']
                                : $existingPrice->profit_margin,
                            'min_quantity' => $priceData['min_quantity'] ?? 1.0000,
                        ]);
                    } else {
                        $productUnit->prices()->create([
                            'product_id' => $product->id,
                            'price_list_id' => $priceListId,
                            'price' => $priceData['price'],
                            'profit_margin' => $priceData['profit_margin'] ?? null,
                            'min_quantity' => $priceData['min_quantity'] ?? 1.0000,
                        ]);
                    }
                }
            }

            // مزامنة الباركودات التابعة للوحدة في مكانها مع تنظيف أي سجل محذوف منطقياً يحجز نفس الباركود
            if (isset($unitData['barcodes'])) {
                $cleanBarcodes = collect($unitData['barcodes'])
                    ->filter(fn ($b) => is_string($b) && trim($b) !== '')
                    ->map(fn ($b) => trim($b))
                    ->unique()
                    ->values()
                    ->all();

                $deleteBarcodesQuery = $productUnit->barcodes()->withTrashed();
                if ($cleanBarcodes !== []) {
                    $deleteBarcodesQuery->whereNotIn('barcode', $cleanBarcodes);
                }
                $deleteBarcodesQuery->forceDelete();

                foreach ($cleanBarcodes as $barcode) {
                    /** @var ProductBarcode|null $existingBarcode */
                    $existingBarcode = ProductBarcode::withTrashed()
                        ->where('barcode', $barcode)
                        ->first();

                    if ($existingBarcode) {
                        if ((int) $existingBarcode->product_unit_id === (int) $productUnit->id) {
                            if ($existingBarcode->trashed()) {
                                $existingBarcode->restore();
                            }
                            if ((int) $existingBarcode->product_id !== (int) $product->id) {
                                $existingBarcode->update(['product_id' => $product->id]);
                            }
                        } elseif ($existingBarcode->trashed()) {
                            $existingBarcode->forceDelete();
                            $productUnit->barcodes()->create([
                                'product_id' => $product->id,
                                'barcode' => $barcode,
                            ]);
                        }
                    } else {
                        $productUnit->barcodes()->create([
                            'product_id' => $product->id,
                            'barcode' => $barcode,
                        ]);
                    }
                }
            }
        }
    }

    /**
     * جلب كتالوج نقطة البيع (التصنيفات المسموحة + الأصناف القابلة للبيع مع الرصيد والأسعار المحسوبة)
     * يخدم وضع المنيو واللمس للمطعم والأصناف السريعة للسوبرماركت دون الحاجة لنص بحث إجباري
     *
     * @param  array<int, int|string>|null  $allowedCategoryIds
     * @return array{categories: Collection, products: Collection}
     */
    public function getPosCatalog(
        ?int $warehouseId = null,
        ?int $priceListId = null,
        ?array $allowedCategoryIds = null,
        ?int $categoryId = null,
        ?string $search = null,
        int $limit = 100,
        ?int $bomWarehouseId = null
    ): array {
        $safeLimit = max(1, min($limit, 200));

        // 1. تحديد نطاق التصنيفات المسموح لنقطة البيع (شاملاً التصنيفات الفرعية شجرياً)
        $scopeCategoryIds = null;
        if ($allowedCategoryIds !== null && $allowedCategoryIds !== []) {
            $scopeCategoryIds = Category::getDescendantIds($allowedCategoryIds);
        }

        // 2. جلب التصنيفات النشطة ضمن نطاق النقطة لعرضها كتبويبات في الكاشير
        $categories = Category::query()
            ->where('is_active', true)
            ->when($scopeCategoryIds !== null, fn ($q) => $q->whereIn('id', $scopeCategoryIds))
            ->with(['parentRecursive'])
            ->withCount([
                'products as sellable_products_count' => fn ($q) => $q
                    ->where('is_active', true)
                    ->where('can_be_sold', true),
            ])
            ->orderBy('parent_id')
            ->orderBy('name')
            ->get();

        // 3. تحديد تصنيفات الفلترة الفعلية للأصناف (مع حظر أي تصنيف خارج نطاق النقطة)
        $productCategoryIds = $scopeCategoryIds;
        if ($categoryId !== null && $categoryId > 0) {
            $selectedCategoryIds = Category::getDescendantIds([$categoryId]);

            if ($scopeCategoryIds !== null) {
                $productCategoryIds = array_values(array_intersect($selectedCategoryIds, $scopeCategoryIds));
            } else {
                $productCategoryIds = $selectedCategoryIds;
            }
        }

        if ($productCategoryIds !== null && $productCategoryIds === []) {
            return [
                'categories' => $categories,
                'products' => new Collection(),
            ];
        }

        $cleanSearch = trim((string) $search);

        // 4. جلب الأصناف القابلة للبيع فقط ضمن النطاق المسموح
        $products = Product::query()
            ->select([
                'id',
                'category_id',
                'name',
                'sku',
                'aliases',
                'type',
                'inventory_policy',
                'tracking_type',
                'cost_price',
                'is_active',
                'can_be_sold',
                'can_be_purchased',
            ])
            ->where('is_active', true)
            ->where('can_be_sold', true)
            ->when($productCategoryIds !== null, fn ($q) => $q->whereIn('category_id', $productCategoryIds))
            ->when($cleanSearch !== '', function ($q) use ($cleanSearch): void {
                $q->where(function ($subQuery) use ($cleanSearch): void {
                    $subQuery->where('name', 'like', "%{$cleanSearch}%")
                        ->orWhere('sku', 'like', "%{$cleanSearch}%")
                        ->orWhere('aliases', 'like', "%{$cleanSearch}%")
                        ->orWhereHas('units.barcodes', function ($barcodeQuery) use ($cleanSearch): void {
                            $barcodeQuery->where('barcode', $cleanSearch);
                        });
                });
            })
            ->with([
                'category',
                'image',
                'units.unit',
                'units.barcodes',
            ])
            ->orderBy('name')
            ->limit($safeLimit)
            ->get();

        foreach ($products as $product) {
            $matchedUnit = $product->units->firstWhere('is_sale_unit', true)
                ?? $product->units->firstWhere('is_base_unit', true)
                ?? $product->units->first();

            $product->matched_unit = $matchedUnit;
            $product->matched_barcode = $matchedUnit?->barcodes?->first()?->barcode;
            $product->matched_serial = null;
            $product->is_serial_barcode = false;
            $product->is_weight_barcode = false;
            $product->scanned_quantity = 1.0000;
        }

        // 5. إلحاق الرصيد المتاح والأسعار المحسوبة لجميع الوحدات وفق مستودع وقائمة أسعار نقطة البيع
        $this->enrichProductsWithStockAndPrice($products, $warehouseId, $priceListId, $bomWarehouseId);

        return [
            'categories' => $categories,
            'products' => $products,
        ];
    }

    /**
     * بحث سريع وفوري يدعم باركود السيريال، باركود الصنف، والبحث النصي المباشر
     * مع دعم العزل الشجري للتصنيفات وصلاحيات البيع والشراء
     *
     * @param  array<int, int|string>|null  $categoryIds
     */
    public function fastSearch(
        string $search,
        ?int $warehouseId = null,
        ?int $priceListId = null,
        int $limit = 10,
        ?array $categoryIds = null,
        ?bool $canBeSold = true,
        ?bool $canBePurchased = null,
        ?int $bomWarehouseId = null
    ): Collection {
        $cleanSearch = trim($search);

        if ($cleanSearch === '') {
            return new Collection();
        }

        // توسيع معرّفات التصنيفات تلقائياً لتشمل كافة الفروع الشجرية التابعة لها
        $allowedCategoryIds = null;
        if ($categoryIds !== null && $categoryIds !== []) {
            $allowedCategoryIds = Category::getDescendantIds($categoryIds);
        }

        // المسار الأول: البحث المباشر برقم السيريال الصريح لأسطوانات الغاز
        $serialMatch = StockSerial::query()
            ->where('serial_number', $cleanSearch)
            ->with([
                'product.category',
                'product.image',
                'product.units.unit',
                'product.units.barcodes',
                'warehouse',
                'location',
            ])
            ->first();

        if ($serialMatch && $serialMatch->product
            && $this->matchesFastSearchFilters($serialMatch->product, $allowedCategoryIds, $canBeSold, $canBePurchased)) {
            $product = $serialMatch->product;
            $matchedUnit = $product->units->firstWhere('is_base_unit', true)
                ?? $product->units->firstWhere('is_sale_unit', true)
                ?? $product->units->first();

            $isWeightSerial = ($product->tracking_type === 'by_weight_serial');
            $gasWeight = (float) ($serialMatch->current_gas_weight ?? 0.0);

            $product->matched_unit = $matchedUnit;
            $product->matched_barcode = null;
            $product->matched_serial = $serialMatch;
            $product->is_serial_barcode = true;
            $product->is_weight_barcode = false;
            $product->scanned_quantity = $isWeightSerial ? $gasWeight : 1.0000;

            $this->enrichProductsWithStockAndPrice(
                new Collection([$product]),
                $warehouseId,
                $priceListId,
                $bomWarehouseId
            );

            return new Collection([$product]);
        }

        // المسار الثاني: البحث التام عن الباركود المباشر عبر الفهرس
        $barcodeMatch = ProductBarcode::query()
            ->where('barcode', $cleanSearch)
            ->with([
                'product.category',
                'product.image',
                'product.units.unit',
                'product.units.barcodes',
                'productUnit.unit',
            ])
            ->first();

        if ($barcodeMatch && $barcodeMatch->product
            && $this->matchesFastSearchFilters($barcodeMatch->product, $allowedCategoryIds, $canBeSold, $canBePurchased)) {
            $product = $barcodeMatch->product;
            $matchedUnit = $barcodeMatch->productUnit
                ?? $product->units->firstWhere('is_sale_unit', true)
                ?? $product->units->firstWhere('is_base_unit', true)
                ?? $product->units->first();

            $product->matched_unit = $matchedUnit;
            $product->matched_barcode = $barcodeMatch->barcode;
            $product->matched_serial = null;
            $product->is_serial_barcode = false;
            $product->is_weight_barcode = false;
            $product->scanned_quantity = 1.0000;

            $this->enrichProductsWithStockAndPrice(
                new Collection([$product]),
                $warehouseId,
                $priceListId,
                $bomWarehouseId
            );

            return new Collection([$product]);
        }

        // المسار الثالث: البحث النصي في الاسم والرمز SKU والأسماء البديلة
        $products = Product::query()
            ->select([
                'id',
                'category_id',
                'name',
                'sku',
                'aliases',
                'type',
                'inventory_policy',
                'tracking_type',
                'cost_price',
                'is_active',
                'can_be_sold',
                'can_be_purchased',
            ])
            ->where('is_active', true)
            ->when($canBeSold !== null, fn ($q) => $q->where('can_be_sold', $canBeSold))
            ->when($canBePurchased !== null, fn ($q) => $q->where('can_be_purchased', $canBePurchased))
            ->when($allowedCategoryIds !== null, fn ($q) => $q->whereIn('category_id', $allowedCategoryIds))
            ->where(function ($q) use ($cleanSearch): void {
                $q->where('name', 'like', "{$cleanSearch}%")
                    ->orWhere('sku', 'like', "{$cleanSearch}%")
                    ->orWhere('aliases', 'like', "%{$cleanSearch}%")
                    ->orWhere('name', 'like', "%{$cleanSearch}%");
            })
            ->with([
                'category',
                'image',
                'units.unit',
                'units.barcodes',
            ])
            ->orderByRaw(
                'CASE WHEN name LIKE ? THEN 1 WHEN sku LIKE ? THEN 2 ELSE 3 END',
                ["{$cleanSearch}%", "{$cleanSearch}%"]
            )
            ->limit($limit)
            ->get();

        foreach ($products as $product) {
            $matchedUnit = $product->units->firstWhere('is_sale_unit', true)
                ?? $product->units->firstWhere('is_base_unit', true)
                ?? $product->units->first();

            $product->matched_unit = $matchedUnit;
            $product->matched_barcode = null;
            $product->matched_serial = null;
            $product->is_serial_barcode = false;
            $product->is_weight_barcode = false;
            $product->scanned_quantity = 1.0000;
        }

        $this->enrichProductsWithStockAndPrice($products, $warehouseId, $priceListId, $bomWarehouseId);

        return $products;
    }

    /**
     * صنف واحد برقمه بنفس شكل نتيجة البحث السريع، أو قائمة فارغة إن لم يكن مسموحاً ببيعه من هذا النطاق
     *
     * @param  array<int, int|string>|null  $categoryIds
     */
    public function findForSale(
        int $productId,
        ?int $warehouseId = null,
        ?int $priceListId = null,
        ?array $categoryIds = null,
        ?int $bomWarehouseId = null
    ): Collection {
        $product = Product::query()
            ->with(['category', 'image', 'units.unit', 'units.barcodes'])
            ->find($productId);
        $allowedCategoryIds = $categoryIds !== null && $categoryIds !== [] ? Category::getDescendantIds($categoryIds) : null;

        if ($product === null || ! $this->matchesFastSearchFilters($product, $allowedCategoryIds, true, null)) {
            return new Collection();
        }

        $product->matched_unit = $product->units->firstWhere('is_sale_unit', true)
            ?? $product->units->firstWhere('is_base_unit', true)
            ?? $product->units->first();
        $product->matched_barcode = null;
        $product->matched_serial = null;
        $product->is_serial_barcode = false;
        $product->is_weight_barcode = false;
        $product->scanned_quantity = 1.0000;

        $products = new Collection([$product]);
        $this->enrichProductsWithStockAndPrice($products, $warehouseId, $priceListId, $bomWarehouseId);

        return $products;
    }

    /**
     * التحقق من مطابقة الصنف لشروط التفعيل وصلاحيات البيع/الشراء ونطاق التصنيفات المسموحة
     *
     * @param  array<int, int>|null  $allowedCategoryIds
     */
    protected function matchesFastSearchFilters(
        Product $product,
        ?array $allowedCategoryIds,
        ?bool $canBeSold,
        ?bool $canBePurchased
    ): bool {
        if (! $product->is_active) {
            return false;
        }

        if ($canBeSold !== null && (bool) $product->can_be_sold !== $canBeSold) {
            return false;
        }

        if ($canBePurchased !== null && (bool) $product->can_be_purchased !== $canBePurchased) {
            return false;
        }

        if ($allowedCategoryIds !== null) {
            if ($product->category_id === null || ! in_array((int) $product->category_id, $allowedCategoryIds, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * إلحاق كميات واضحة بالأصناف دون حفظها في قاعدة البيانات (شاملاً الكمية القابلة للتحضير لأصناف BOM).
     */
    public function enrichInventoryQuantities(
        SupportCollection $products,
        ?int $warehouseId = null,
        ?int $bomWarehouseId = null
    ): SupportCollection {
        if ($products->isEmpty()) {
            return $products;
        }

        $productIds = $products->pluck('id')->all();
        $stockQuery = ProductStock::query()->whereIn('product_id', $productIds);
        if ($warehouseId !== null) {
            $stockQuery->where('warehouse_id', $warehouseId);
        }

        $stocks = $stockQuery->groupBy('product_id')
            ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as stock_qty, COALESCE(SUM(reserved_quantity), 0) as reserved_qty, COALESCE(SUM(quantity - reserved_quantity), 0) as available_qty')
            ->get()
            ->keyBy('product_id');

        $cylinderCounts = $this->buildCylinderCounts($products, $warehouseId);
        $producibleCounts = $this->buildBomProducibleQuantities($products, $bomWarehouseId ?? $warehouseId);

        foreach ($products as $product) {
            $stock = $stocks->get($product->id);
            $product->quantity_warehouse_id = $warehouseId;

            if ($product->skipsStockTracking()) {
                $product->available_quantity = null;
                $product->producible_quantity = null;
            } elseif ($product->deductsBomOnSale()) {
                $producible = (float) ($producibleCounts[(int) $product->id] ?? 0.0);
                $product->producible_quantity = $producible;
                $product->available_quantity = $producible;
            } else {
                $product->producible_quantity = null;
                $product->available_quantity = (float) ($stock?->available_qty ?? 0.0000);
            }

            if ($product->tracking_type === 'by_weight_serial') {
                $counts = $cylinderCounts[(int) $product->id];
                $product->gas_stock_kg = (float) ($stock?->stock_qty ?? 0.0000);
                $product->gas_reserved_kg = (float) ($stock?->reserved_qty ?? 0.0000);
                $product->gas_available_kg = (float) ($stock?->available_qty ?? 0.0000);
                $product->cylinders_by_status = $counts;
                $product->cylinders_count = array_sum($counts);
            } else {
                $product->gas_stock_kg = null;
                $product->gas_reserved_kg = null;
                $product->gas_available_kg = null;
                $product->cylinders_by_status = null;
                $product->cylinders_count = null;
            }
        }

        return $products;
    }

    /**
     * حساب الكمية القابلة للتحضير لأصناف BOM من أرصدة المواد الأولية باستعلامين مجمّعين فقط (صفر N+1).
     *
     * @return array<int, float>
     */
    protected function buildBomProducibleQuantities(SupportCollection $products, ?int $rawWarehouseId): array
    {
        $bomProductIds = $products
            ->filter(fn (Product $product): bool => $product->deductsBomOnSale())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($bomProductIds === []) {
            return [];
        }

        $activeBomsByProduct = Bom::query()
            ->with(['items.productUnit', 'productUnit'])
            ->whereIn('product_id', $bomProductIds)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            ->map(fn (SupportCollection $group): ?Bom => $group->first());

        $rawMaterialIds = $activeBomsByProduct
            ->filter()
            ->flatMap(fn (Bom $bom) => $bom->items->pluck('raw_material_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $rawStocks = collect();
        if ($rawMaterialIds !== []) {
            $rawQuery = ProductStock::query()->whereIn('product_id', $rawMaterialIds);
            if ($rawWarehouseId !== null) {
                $rawQuery->where('warehouse_id', $rawWarehouseId);
            }

            $rawStocks = $rawQuery
                ->groupBy('product_id')
                ->selectRaw('product_id, COALESCE(SUM(quantity - reserved_quantity), 0) as available_qty')
                ->get()
                ->keyBy('product_id');
        }

        $result = [];

        foreach ($bomProductIds as $productId) {
            /** @var Bom|null $bom */
            $bom = $activeBomsByProduct->get($productId);
            if (! $bom || $bom->items->isEmpty()) {
                $result[$productId] = 0.0;
                continue;
            }

            $bomOutputQty = (float) $bom->quantity > 0 ? (float) $bom->quantity : 1.0;
            $bomOutputFactor = $bom->productUnit && (float) $bom->productUnit->conversion_factor > 0
                ? (float) $bom->productUnit->conversion_factor
                : 1.0;
            $bomBaseOutput = max(0.000001, $bomOutputQty * $bomOutputFactor);

            $minProducible = INF;

            foreach ($bom->items as $bomItem) {
                $rawAvail = max(0.0, (float) ($rawStocks->get($bomItem->raw_material_id)?->available_qty ?? 0.0));
                $wasteFactor = 1.0 + ((float) $bomItem->waste_percentage / 100);
                $rawUnitFactor = $bomItem->productUnit && (float) $bomItem->productUnit->conversion_factor > 0
                    ? (float) $bomItem->productUnit->conversion_factor
                    : 1.0;

                $requiredPerUnit = ((float) $bomItem->quantity * $wasteFactor * $rawUnitFactor) / $bomBaseOutput;
                if ($requiredPerUnit <= 0) {
                    continue;
                }

                $possible = floor(($rawAvail + 1e-9) / $requiredPerUnit);
                if ($possible < $minProducible) {
                    $minProducible = $possible;
                }
            }

            $result[$productId] = $minProducible === INF ? 0.0 : max(0.0, (float) $minProducible);
        }

        return $result;
    }

    /**
     * عد الأسطوانات من السجلات الفعلية، لا من أوزان الغاز أو عدد سطور المستندات.
     */
    protected function buildCylinderCounts(SupportCollection $products, ?int $warehouseId): array
    {
        $weightProductIds = $products
            ->filter(fn ($product): bool => $product->tracking_type === 'by_weight_serial')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($weightProductIds === []) {
            return [];
        }

        $emptyCounts = [
            StockSerialStatus::IN_STOCK->value => 0,
            StockSerialStatus::IN_SERVICE->value => 0,
            StockSerialStatus::EMPTY->value => 0,
            StockSerialStatus::IN_MAINTENANCE->value => 0,
        ];
        $countsByProduct = [];
        foreach ($weightProductIds as $productId) {
            $countsByProduct[$productId] = $emptyCounts;
        }

        $serialQuery = StockSerial::query()
            ->whereIn('product_id', $weightProductIds)
            ->whereNotNull('warehouse_id')
            ->whereIn('status', array_keys($emptyCounts));
        if ($warehouseId !== null) {
            $serialQuery->where('warehouse_id', $warehouseId);
        }

        $rows = $serialQuery->selectRaw('product_id, status, COUNT(*) as cylinder_count')
            ->groupBy('product_id', 'status')
            ->get();

        foreach ($rows as $row) {
            $status = $row->status instanceof StockSerialStatus
                ? $row->status->value
                : (string) $row->status;
            $countsByProduct[(int) $row->product_id][$status] = (int) $row->cylinder_count;
        }

        return $countsByProduct;
    }

    /**
     * تزويد الأصناف بالكميات المنفصلة وسعر البيع المحسوب للصنف ولكل وحدة من وحداته.
     */
    protected function enrichProductsWithStockAndPrice(
        Collection $products,
        ?int $warehouseId,
        ?int $priceListId,
        ?int $bomWarehouseId = null
    ): void {
        if ($products->isEmpty()) {
            return;
        }

        $this->enrichInventoryQuantities($products, $warehouseId, $bomWarehouseId);
        $productIds = $products->pluck('id')->all();
        $pricesByProductUnit = ProductPrice::query()
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_unit_id');

        foreach ($products as $product) {
            $baseCost = (float) ($product->cost_price ?? 0.0000);

            if ($product->relationLoaded('units')) {
                foreach ($product->units as $productUnit) {
                    $productUnit->resolved_price = $this->resolveUnitPrice(
                        $pricesByProductUnit->get($productUnit->id),
                        $priceListId,
                        $baseCost,
                        (float) ($productUnit->conversion_factor ?? 1.0)
                    );
                }
            }

            /** @var ProductUnit|null $matchedUnit */
            $matchedUnit = $product->matched_unit;
            if (! $matchedUnit) {
                $product->resolved_price = $baseCost;
                continue;
            }

            $matchedPrice = $this->resolveUnitPrice(
                $pricesByProductUnit->get($matchedUnit->id),
                $priceListId,
                $baseCost,
                (float) ($matchedUnit->conversion_factor ?? 1.0)
            );

            $matchedUnit->resolved_price = $matchedPrice;
            $product->resolved_price = $matchedPrice;
        }
    }

    /**
     * حساب سعر وحدة واحدة حسب قائمة الأسعار المطلوبة مع fallback لأول سعر مسجل أو التكلفة المضروبة بمعامل التحويل
     */
    protected function resolveUnitPrice(
        ?SupportCollection $unitPrices,
        ?int $priceListId,
        float $baseCost,
        float $conversionFactor
    ): float {
        if ($unitPrices !== null && $unitPrices->isNotEmpty()) {
            $priceRecord = null;
            if ($priceListId !== null) {
                $priceRecord = $unitPrices->firstWhere('price_list_id', $priceListId);
            }

            if (! $priceRecord) {
                $priceRecord = $unitPrices->first();
            }

            if ($priceRecord) {
                return (float) $priceRecord->price;
            }
        }

        $factor = $conversionFactor > 0 ? $conversionFactor : 1.0;

        return round($baseCost * $factor, 4);
    }

    /**
     * حفظ الوحدات والأسعار والباركودات عند إنشاء صنف جديد لأول مرة
     */
    protected function saveProductUnits(Product $product, array $unitsData): void
    {
        $uniqueUnits = collect($unitsData)->unique('unit_id')->values()->all();

        foreach ($uniqueUnits as $unitData) {
            $productUnit = $product->units()->create([
                'unit_id' => $unitData['unit_id'],
                'conversion_factor' => $unitData['conversion_factor'],
                'is_base_unit' => $unitData['is_base_unit'],
                'is_purchase_unit' => $unitData['is_purchase_unit'] ?? false,
                'is_sale_unit' => $unitData['is_sale_unit'] ?? false,
            ]);

            if (! empty($unitData['prices'])) {
                $uniquePrices = collect($unitData['prices'])
                    ->filter(fn ($p) => ! empty($p['price_list_id']))
                    ->unique('price_list_id')
                    ->values();

                foreach ($uniquePrices as $priceData) {
                    $productUnit->prices()->create([
                        'product_id' => $product->id,
                        'price_list_id' => $priceData['price_list_id'],
                        'price' => $priceData['price'],
                        'profit_margin' => $priceData['profit_margin'] ?? null,
                        'min_quantity' => $priceData['min_quantity'] ?? 1.0000,
                    ]);
                }
            }

            if (! empty($unitData['barcodes'])) {
                $cleanBarcodes = collect($unitData['barcodes'])
                    ->filter(fn ($b) => is_string($b) && trim($b) !== '')
                    ->map(fn ($b) => trim($b))
                    ->unique()
                    ->values();

                foreach ($cleanBarcodes as $barcode) {
                    ProductBarcode::onlyTrashed()
                        ->where('barcode', $barcode)
                        ->forceDelete();

                    $productUnit->barcodes()->create([
                        'product_id' => $product->id,
                        'barcode' => $barcode,
                    ]);
                }
            }
        }
    }

    /**
     * حفظ قواعد إعادة الطلب المربوطة بالمستودعات
     */
    protected function saveReorderRules(Product $product, array $rulesData): void
    {
        foreach ($rulesData as $ruleData) {
            $product->reorderRules()->create([
                'warehouse_id' => $ruleData['warehouse_id'],
                'min_quantity' => $ruleData['min_quantity'] ?? 0.0000,
                'max_quantity' => $ruleData['max_quantity'] ?? 0.0000,
                'reorder_quantity' => $ruleData['reorder_quantity'] ?? 0.0000,
                'is_active' => $ruleData['is_active'] ?? true,
            ]);
        }
    }

    /**
     * الحذف النهائي للعلاقات الفرعية للصنف
     */
    protected function forceDeleteProductRelations(Product $product): void
    {
        foreach ($product->units as $productUnit) {
            $productUnit->barcodes()->withTrashed()->forceDelete();
            $productUnit->prices()->withTrashed()->forceDelete();
            $productUnit->delete();
        }

        foreach ($product->boms()->withTrashed()->get() as $bom) {
            $bom->items()->withTrashed()->forceDelete();
            $bom->forceDelete();
        }

        $product->reorderRules()->withTrashed()->forceDelete();
    }
}