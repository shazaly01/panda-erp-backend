<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Services\ProductService;
use App\Modules\Kitchen\Services\SalesConsumptionService;
use App\Modules\Sales\Http\Requests\Terminal\StorePosTerminalRequest;
use App\Modules\Sales\Http\Requests\Terminal\UpdatePosTerminalRequest;
use App\Modules\Sales\Http\Resources\PosTerminalResource;
use App\Modules\Sales\Models\PosTerminal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class PosTerminalController extends Controller
{
    public function __construct(
        protected ProductService $productService,
        protected SalesConsumptionService $kitchen
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', PosTerminal::class);

        $query = PosTerminal::query()
            ->with($this->terminalRelations())
            ->withCount(['shifts', 'openShifts', 'tables']);

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', (int) $request->input('warehouse_id'));
        }

        if ($request->filled('cost_center_id')) {
            $query->where('cost_center_id', (int) $request->input('cost_center_id'));
        }

        if ($request->filled('ui_mode')) {
            $query->where('ui_mode', (string) $request->input('ui_mode'));
        }

        if ($request->has('is_active') && $request->input('is_active') !== '') {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $perPage = (int) $request->input('per_page', 15);
        $terminals = $query->orderBy('name')->paginate($perPage);

        return PosTerminalResource::collection($terminals);
    }

    /**
     * إرجاع نقاط البيع النشطة والمصرّح بها للمستخدم الحالي عند فتح الوردية أو الدخول للكاشير
     */
    public function available(Request $request): AnonymousResourceCollection
    {
        $this->authorize('accessAvailable', PosTerminal::class);

        $user = $request->user();
        $isSuperAdmin = $user->hasRole('Super Admin');

        $query = PosTerminal::query()
            ->active()
            ->with($this->terminalRelations())
            ->withCount('openShifts')
            ->orderBy('name');

        if ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }

        $terminals = $query->get();

        if (! $isSuperAdmin) {
            $userId = (int) $user->id;
            $terminals = $terminals
                ->filter(static fn (PosTerminal $terminal): bool => $terminal->isUserAllowed($userId))
                ->values();
        }

        $defaultTerminalId = $user->default_pos_terminal_id
            ? (int) $user->default_pos_terminal_id
            : null;

        return PosTerminalResource::collection($terminals)->additional([
            'meta' => [
                'default_pos_terminal_id' => $defaultTerminalId,
            ],
        ]);
    }

    public function store(StorePosTerminalRequest $request): JsonResponse
    {
        $this->authorize('create', PosTerminal::class);

        $data = $this->normalizeTerminalPayload($request->validated());
        $userId = (int) $request->user()->id;

        $terminal = PosTerminal::create([
            'code' => $data['code'] ?? null,
            'name' => $data['name'],
            'branch_id' => $data['branch_id'] ?? null,
            'warehouse_id' => $data['warehouse_id'],
            'cost_center_id' => $data['cost_center_id'] ?? null,
            'price_list_id' => $data['price_list_id'] ?? null,
            'box_id' => $data['box_id'] ?? null,
            'bank_account_id' => $data['bank_account_id'] ?? null,
            'default_partner_id' => $data['default_partner_id'] ?? null,
            'ui_mode' => $data['ui_mode'] ?? PosTerminal::UI_MODE_RETAIL_BARCODE,
            'allowed_category_ids' => $data['allowed_category_ids'] ?? null,
            'allowed_user_ids' => $data['allowed_user_ids'] ?? null,
            'settings' => $data['settings'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $terminal->load($this->terminalRelations())->loadCount(['shifts', 'openShifts', 'tables']);

        return (new PosTerminalResource($terminal))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('view', $posTerminal);

        $posTerminal->load($this->terminalRelations())->loadCount(['shifts', 'openShifts', 'tables']);

        return (new PosTerminalResource($posTerminal))->response();
    }

    public function update(UpdatePosTerminalRequest $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('update', $posTerminal);

        $data = $this->normalizeTerminalPayload($request->validated());
        $data['updated_by'] = (int) $request->user()->id;

        $posTerminal->update($data);
        $posTerminal->refresh()->load($this->terminalRelations())->loadCount(['shifts', 'openShifts', 'tables']);

        return (new PosTerminalResource($posTerminal))->response();
    }

    public function destroy(PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('delete', $posTerminal);

        if ($posTerminal->shifts()->exists()) {
            return response()->json([
                'message' => 'لا يمكن حذف نقطة البيع لارتباطها بورديات مسجلة. يمكنك تعطيلها بدلاً من الحذف.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $posTerminal->delete();

        return response()->json([
            'message' => 'تم حذف نقطة البيع بنجاح.',
        ], Response::HTTP_OK);
    }

    /**
     * جلب كتالوج نقطة البيع (التصنيفات المسموحة والأصناف القابلة للبيع مع الرصيد والأسعار المحسوبة)
     */
    public function catalog(Request $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('viewCatalog', $posTerminal);

        $categoryId = $request->filled('category_id') ? (int) $request->input('category_id') : null;
        $search = $request->filled('search') ? (string) $request->input('search') : null;
        $limit = (int) $request->input('limit', 100);

        $catalog = $this->productService->getPosCatalog(
            warehouseId: (int) $posTerminal->warehouse_id,
            priceListId: $posTerminal->price_list_id ? (int) $posTerminal->price_list_id : null,
            allowedCategoryIds: $posTerminal->getNormalizedAllowedCategoryIds(),
            categoryId: $categoryId,
            search: $search,
            limit: $limit,
            bomWarehouseId: $posTerminal->getEffectiveBomWarehouseId()
        );

        $posTerminal->load($this->terminalRelations());

        $categories = $catalog['categories']
            ->map(static fn (Category $category): array => [
                'id' => $category->id,
                'parent_id' => $category->parent_id,
                'code' => $category->code,
                'name' => $category->name,
                'full_path' => $category->full_path,
                'sellable_products_count' => (int) ($category->sellable_products_count ?? 0),
            ])
            ->values();

        $prepared = $this->kitchen->preparedProducts($catalog['products'], $posTerminal->cost_center_id ? (int) $posTerminal->cost_center_id : null);

        $products = $catalog['products']
            ->map(fn (Product $product): array => $this->formatCatalogProduct($product, isset($prepared[$product->id])))
            ->values();

        return response()->json([
            'data' => [
                'terminal' => (new PosTerminalResource($posTerminal))->resolve($request),
                'categories' => $categories,
                'products' => $products,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * بحث فوري ومعزول بالباركود أو السيريال أو الاسم وفق إعدادات نقطة البيع المقفولة من السيرفر،
     * أو صنف واحد برقمه (product_id)
     */
    public function search(Request $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('viewCatalog', $posTerminal);

        $productId = $request->integer('product_id');
        $queryText = trim((string) $request->input('q', $request->input('search', '')));
        if ($queryText === '' && $productId <= 0) {
            return response()->json([
                'data' => [],
            ], Response::HTTP_OK);
        }

        $limit = max(1, min((int) $request->input('limit', 15), 50));

        $products = $productId > 0
            ? $this->productService->findForSale(
                productId: $productId,
                warehouseId: (int) $posTerminal->warehouse_id,
                priceListId: $posTerminal->price_list_id ? (int) $posTerminal->price_list_id : null,
                categoryIds: $posTerminal->getNormalizedAllowedCategoryIds(),
                bomWarehouseId: $posTerminal->getEffectiveBomWarehouseId()
            )
            : $this->productService->fastSearch(
                search: $queryText,
                warehouseId: (int) $posTerminal->warehouse_id,
                priceListId: $posTerminal->price_list_id ? (int) $posTerminal->price_list_id : null,
                limit: $limit,
                categoryIds: $posTerminal->getNormalizedAllowedCategoryIds(),
                canBeSold: true,
                canBePurchased: null,
                bomWarehouseId: $posTerminal->getEffectiveBomWarehouseId()
            );

        $prepared = $this->kitchen->preparedProducts($products, $posTerminal->cost_center_id ? (int) $posTerminal->cost_center_id : null);

        return response()->json([
            'data' => $products
                ->map(fn (Product $product): array => $this->formatCatalogProduct($product, isset($prepared[$product->id])))
                ->values(),
        ], Response::HTTP_OK);
    }

    /**
     * تنسيق بيانات الصنف ووحداته وأسعارها المحسوبة للعرض السريع داخل الكتالوج والبحث الفوري
     *
     * $isKitchenPrepared: يحضّره قسم مطبخ، فلا يقيّد بيعه رصيد المخزن
     *
     * @return array<string, mixed>
     */
    protected function formatCatalogProduct(Product $product, bool $isKitchenPrepared = false): array
    {
        $skipsStock = $isKitchenPrepared || $product->skipsStockTracking();

        /** @var ProductUnit|null $matchedUnit */
        $matchedUnit = $product->matched_unit;

        $units = $product->units
            ->map(static fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'unit_id' => $unit->unit_id,
                'unit_name' => $unit->unit?->name,
                'conversion_factor' => (float) $unit->conversion_factor,
                'is_base_unit' => (bool) $unit->is_base_unit,
                'is_sale_unit' => (bool) $unit->is_sale_unit,
                'resolved_price' => (float) ($unit->resolved_price ?? 0.0),
                'min_allowed_price' => (float) ($unit->min_allowed_price ?? 0.0),
                'barcodes' => $unit->barcodes->pluck('barcode')->values()->all(),
            ])
            ->values();

        return [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'name' => $product->name,
            'sku' => $product->sku,
            'aliases' => $product->aliases,
            'type' => $product->type,
            'inventory_policy' => $product->inventory_policy,
            'effective_inventory_policy' => $isKitchenPrepared ? Product::POLICY_NO_STOCK_DEDUCTION : $product->effectiveInventoryPolicy(),
            'tracking_type' => $product->tracking_type,
            'resolved_price' => (float) ($product->resolved_price ?? 0.0),
            'available_quantity' => $skipsStock
                ? null
                : (float) ($product->available_quantity ?? 0.0),
            'producible_quantity' => ! $isKitchenPrepared && ($product->producible_quantity ?? null) !== null
                ? (float) $product->producible_quantity
                : null,
            'cylinders_count' => $product->cylinders_count,
            'scanned_quantity' => (float) ($product->scanned_quantity ?? 1.0),
            'matched_barcode' => $product->matched_barcode,
            'is_serial_barcode' => (bool) ($product->is_serial_barcode ?? false),
            'matched_serial' => $product->matched_serial ? [
                'id' => $product->matched_serial->id,
                'serial_number' => $product->matched_serial->serial_number,
                'current_gas_weight' => $product->matched_serial->current_gas_weight !== null
                    ? (float) $product->matched_serial->current_gas_weight
                    : null,
            ] : null,
            'matched_unit' => $matchedUnit ? [
                'id' => $matchedUnit->id,
                'unit_id' => $matchedUnit->unit_id,
                'unit_name' => $matchedUnit->unit?->name,
                'conversion_factor' => (float) $matchedUnit->conversion_factor,
                'is_base_unit' => (bool) $matchedUnit->is_base_unit,
                'is_sale_unit' => (bool) $matchedUnit->is_sale_unit,
                'resolved_price' => (float) ($matchedUnit->resolved_price ?? $product->resolved_price ?? 0.0),
                'min_allowed_price' => (float) ($matchedUnit->min_allowed_price ?? 0.0),
            ] : null,
            'units' => $units,
        ];
    }

    /**
     * توحيد مصفوفات العزل الاختيارية بحيث تُخزن المصفوفة الفارغة كـ null (مفتوح للكل)
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeTerminalPayload(array $data): array
    {
        foreach (['allowed_category_ids', 'allowed_user_ids'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            if (! is_array($data[$key]) || $data[$key] === []) {
                $data[$key] = null;
                continue;
            }

            $normalized = array_values(array_unique(array_filter(
                array_map('intval', $data[$key]),
                static fn (int $id): bool => $id > 0
            )));

            $data[$key] = $normalized !== [] ? $normalized : null;
        }

        return $data;
    }

    /**
     * @return array<int, string>
     */
    protected function terminalRelations(): array
    {
        return [
            'warehouse',
            'bomWarehouse',
            'costCenter',
            'priceList',
            'box',
            'bankAccount',
            'defaultPartner',
            'openShifts.user',
            'openShift.user',
        ];
    }
}