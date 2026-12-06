<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Http\Requests\Products\FastSearchProductRequest;
use App\Modules\Inventory\Http\Requests\Products\StoreProductRequest;
use App\Modules\Inventory\Http\Requests\Products\UpdateProductRequest;
use App\Modules\Inventory\Http\Resources\PosProductResource;
use App\Modules\Inventory\Http\Resources\ProductResource;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductController extends Controller
{
    /**
     * حقن خدمة الأصناف داخل المتحكم
     */
    public function __construct(
        protected ProductService $productService
    ) {}

    /**
     * نقطة بحث فائقة السرعة لنقاط البيع، الكاشير، والسوبرماركت
     */
    public function fastSearch(FastSearchProductRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Product::class);

        $search = (string) $request->input('query');
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->input('warehouse_id') : null;
        $priceListId = $request->filled('price_list_id') ? (int) $request->input('price_list_id') : null;
        $limit = (int) $request->input('limit', 10);

        $categoryIds = [];
        if ($request->filled('category_ids') && is_array($request->input('category_ids'))) {
            $categoryIds = array_merge($categoryIds, $request->input('category_ids'));
        }
        if ($request->filled('category_id')) {
            $categoryIds[] = (int) $request->input('category_id');
        }
        $categoryIds = $categoryIds !== []
            ? array_values(array_unique(array_map('intval', $categoryIds)))
            : null;

        $canBePurchased = $request->filled('can_be_purchased')
            ? $request->boolean('can_be_purchased')
            : null;

        // الافتراضي لنقطة البيع هو الأصناف القابلة للبيع فقط، إلا إذا كان البحث موجهاً للمشتريات
        if ($request->filled('can_be_sold')) {
            $canBeSold = $request->boolean('can_be_sold');
        } elseif ($canBePurchased !== null) {
            $canBeSold = null;
        } else {
            $canBeSold = true;
        }

        $products = $this->productService->fastSearch(
            search: $search,
            warehouseId: $warehouseId,
            priceListId: $priceListId,
            limit: $limit,
            categoryIds: $categoryIds,
            canBeSold: $canBeSold,
            canBePurchased: $canBePurchased
        );

        return PosProductResource::collection($products);
    }

    /**
     * عرض قائمة الأصناف المفلترة
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Product::class);

        $query = Product::query()
            ->with([
                'category',
                'image',
                'units.unit',
                'units.prices.priceList',
                'units.barcodes',
                'reorderRules.warehouse',
            ]);

        $warehouseId = $request->input('store_id') ?? $request->input('warehouse_id');
        $quantityWarehouseId = $warehouseId ? (int) $warehouseId : null;

        if ($warehouseId) {
            $query->withSum([
                'stocks as product_stocks_sum_quantity' => function ($q) use ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                },
            ], 'quantity');
        } else {
            $query->withSum('stocks as product_stocks_sum_quantity', 'quantity');
        }

        if ($request->filled('category_id')) {
            $categoryIds = Category::getDescendantIds([(int) $request->input('category_id')]);
            if ($categoryIds !== []) {
                $query->whereIn('category_id', $categoryIds);
            }
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('aliases', 'like', "%{$search}%")
                    ->orWhereHas('barcodes', function ($b) use ($search) {
                        $b->where('barcode', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('can_be_sold')) {
            $query->where('can_be_sold', $request->boolean('can_be_sold'));
        }

        if ($request->filled('can_be_purchased')) {
            $query->where('can_be_purchased', $request->boolean('can_be_purchased'));
        }

        if ($request->boolean('all')) {
            $products = $query->latest('id')->get();
            $products = $this->productService->enrichInventoryQuantities($products, $quantityWarehouseId);
        } else {
            $perPage = (int) $request->input('per_page', 15);
            $products = $query->latest('id')->paginate($perPage);
            $products->setCollection(
                $this->productService->enrichInventoryQuantities(
                    $products->getCollection(),
                    $quantityWarehouseId
                )
            );
        }

        return ProductResource::collection($products);
    }

    /**
     * إنشاء صنف جديد باستخدام StoreProductRequest
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->productService->createProduct(
            $request->validated(),
            $request->file('image'),
            (int) $request->user()->id
        );

        return response()->json([
            'message' => 'تم إنشاء الصنف بنجاح',
            'data' => new ProductResource($product),
        ], 201);
    }

    /**
     * عرض تفاصيل صنف محدد مع وحداته وأسعاره ومكونات التجميع الافتراضية وصورته
     */
    public function show(Product $product): ProductResource
    {
        $this->authorize('view', $product);

        $product->load([
            'category',
            'image',
            'units.unit',
            'units.prices.priceList',
            'units.barcodes',
            'reorderRules.warehouse',
            'boms.items.rawMaterial.units.unit',
            'boms.items.productUnit.unit',
        ]);

        return new ProductResource($product);
    }

    /**
     * تحديث بيانات صنف قائم باستخدام UpdateProductRequest
     */
    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $updatedProduct = $this->productService->updateProduct(
            $product,
            $request->validated(),
            $request->file('image'),
            (int) $request->user()->id
        );

        return response()->json([
            'message' => 'تم تحديث الصنف بنجاح',
            'data' => new ProductResource($updatedProduct),
        ]);
    }

    /**
     * حذف صنف محدد
     */
    public function destroy(Product $product): JsonResponse
    {
        $this->authorize('delete', $product);

        $this->productService->deleteProduct($product);

        return response()->json([
            'message' => 'تم حذف الصنف بنجاح',
        ]);
    }
}