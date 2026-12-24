<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Enums\PartnerTaxTreatment;
use App\Modules\Core\Enums\PartnerType;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\Bom;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\ProductService;
use App\Modules\Sales\Models\PosShift;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\ApiTestCase;

class PosInventoryPolicyTest extends ApiTestCase
{
    protected SalesInvoiceService $salesInvoiceService;
    protected SalesReturnService $salesReturnService;
    protected ProductService $productService;

    protected Warehouse $hallWarehouse;
    protected Warehouse $kitchenWarehouse;
    protected Category $category;
    protected Unit $pieceUnit;
    protected Unit $kgUnit;
    protected Partner $customer;
    protected Currency $currency;
    protected Account $cogsAccount;
    protected Account $inventoryAssetAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->adminUser->update(['stock_control' => true]);

        $this->salesInvoiceService = app(SalesInvoiceService::class);
        $this->salesReturnService = app(SalesReturnService::class);
        $this->productService = app(ProductService::class);

        $this->currency = Currency::create([
            'code' => 'SDG',
            'name' => 'جنيه',
            'symbol' => 'ج.س',
            'exchange_rate' => 1.0000,
            'is_base' => true,
            'is_active' => true,
        ]);

        FiscalYear::create([
            'name' => 'FY-' . now()->year,
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
            'status' => FiscalYearStatus::Open,
        ]);

        $this->seedSalesAccounts();

        $this->hallWarehouse = Warehouse::create([
            'name' => 'مخزن الصالة',
            'code' => 'WH-HALL',
            'is_active' => true,
        ]);

        $this->kitchenWarehouse = Warehouse::create([
            'name' => 'مخزن المطبخ',
            'code' => 'WH-KITCHEN',
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'name' => 'المطعم',
            'code' => 'CAT-REST',
            'is_active' => true,
        ]);

        $this->pieceUnit = Unit::create([
            'name' => 'حبة',
            'symbol' => 'pcs',
            'is_active' => true,
        ]);

        $this->kgUnit = Unit::create([
            'name' => 'كجم',
            'symbol' => 'kg',
            'is_active' => true,
        ]);

        $this->customer = Partner::create([
            'partner_code' => 'CUS-001',
            'type' => PartnerType::PERSON,
            'name' => 'عميل نقدي',
            'is_customer' => true,
            'is_supplier' => false,
            'status' => PartnerStatus::ACTIVE,
            'tax_treatment' => PartnerTaxTreatment::EXEMPT,
        ]);
    }

    protected function seedSalesAccounts(): void
    {
        $defs = [
            ['key' => 'sales_receivables', 'code' => '11201', 'name' => 'الذمم المدينة', 'type' => AccountType::ASSET, 'nature' => AccountNature::Debit],
            ['key' => 'inventory_asset', 'code' => '11301', 'name' => 'المخزون', 'type' => AccountType::ASSET, 'nature' => AccountNature::Debit],
            ['key' => 'tax_vat_output', 'code' => '21201', 'name' => 'ضريبة المخرجات', 'type' => AccountType::LIABILITY, 'nature' => AccountNature::Credit],
            ['key' => 'sales_revenue', 'code' => '4101', 'name' => 'إيرادات المبيعات', 'type' => AccountType::REVENUE, 'nature' => AccountNature::Credit],
            ['key' => 'sales_returns', 'code' => '4102', 'name' => 'مردودات المبيعات', 'type' => AccountType::REVENUE, 'nature' => AccountNature::Debit],
            ['key' => 'sales_discount_allowed', 'code' => '4103', 'name' => 'خصم مسموح به', 'type' => AccountType::REVENUE, 'nature' => AccountNature::Debit],
            ['key' => 'sales_cogs', 'code' => '5101', 'name' => 'تكلفة البضاعة المباعة', 'type' => AccountType::EXPENSE, 'nature' => AccountNature::Debit],
        ];

        foreach ($defs as $def) {
            $account = Account::create([
                'code' => $def['code'],
                'name' => $def['name'],
                'type' => $def['type'],
                'nature' => $def['nature'],
                'is_transactional' => true,
                'is_active' => true,
            ]);

            AccountMapping::create([
                'key' => $def['key'],
                'name' => $def['name'],
                'account_id' => $account->id,
                'is_system' => true,
            ]);

            if ($def['key'] === 'sales_cogs') {
                $this->cogsAccount = $account;
            }
            if ($def['key'] === 'inventory_asset') {
                $this->inventoryAssetAccount = $account;
            }
        }
    }

    protected function makeTerminalAndShift(string $stockMode, ?int $bomWarehouseId = null): array
    {
        $terminal = PosTerminal::create([
            'code' => 'POS-' . uniqid(),
            'name' => 'كاشير المطعم',
            'warehouse_id' => $this->hallWarehouse->id,
            'bom_warehouse_id' => $bomWarehouseId,
            'default_partner_id' => $this->customer->id,
            'ui_mode' => PosTerminal::UI_MODE_TOUCH_MENU,
            'settings' => [
                'stock_enforcement_mode' => $stockMode,
            ],
            'is_active' => true,
        ]);

        $shift = PosShift::create([
            'shift_number' => 'SH-' . uniqid(),
            'pos_terminal_id' => $terminal->id,
            'user_id' => $this->adminUser->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'status' => 'open',
            'opening_cash' => 0,
        ]);

        return [$terminal, $shift];
    }

    protected function createProductWithUnit(
        string $name,
        string $type,
        string $policy,
        float $costPrice,
        Unit $unit
    ): array {
        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => $name,
            'type' => $type,
            'inventory_policy' => $policy,
            'tracking_type' => 'none',
            'valuation_method' => 'avco',
            'cost_price' => $costPrice,
            'is_active' => true,
            'can_be_sold' => $type !== Product::TYPE_RAW_MATERIAL,
            'can_be_purchased' => $type !== Product::TYPE_COMPOSITE,
        ]);

        $productUnit = ProductUnit::create([
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'conversion_factor' => 1,
            'is_base_unit' => true,
            'is_purchase_unit' => true,
            'is_sale_unit' => true,
        ]);

        return [$product, $productUnit];
    }

    #[Test]
    public function no_stock_deduction_dish_sells_at_zero_stock_without_movements_or_cogs(): void
    {
        [$terminal, $shift] = $this->makeTerminalAndShift(PosTerminal::STOCK_MODE_STRICT);
        [$dish, $dishUnit] = $this->createProductWithUnit(
            'طبق فول مدمس',
            Product::TYPE_COMPOSITE,
            Product::POLICY_NO_STOCK_DEDUCTION,
            15.0,
            $this->pieceUnit
        );

        // 1. الكتالوج يعيد available_quantity = null (لا يعرض 0)
        $catalog = $this->productService->getPosCatalog(
            warehouseId: $terminal->warehouse_id,
            bomWarehouseId: $terminal->getEffectiveBomWarehouseId()
        );
        $catalogDish = $catalog['products']->firstWhere('id', $dish->id);
        $this->assertNotNull($catalogDish);
        $this->assertNull($catalogDish->available_quantity);
        $this->assertSame(Product::POLICY_NO_STOCK_DEDUCTION, $catalogDish->effectiveInventoryPolicy());

        // 2. البيع والترحيل ينجحان حتى مع strict و stock_control = true ورصيد = 0
        $invoice = $this->salesInvoiceService->create([
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'auto_post' => true,
            'items' => [
                [
                    'product_id' => $dish->id,
                    'unit_id' => $this->pieceUnit->id,
                    'quantity' => 3,
                    'unit_price' => 50,
                ],
            ],
        ], $this->adminUser->id);

        $this->assertSame('posted', $invoice->posting_status);
        $this->assertSame(0, StockMovement::where('reference_type', SalesInvoice::class)->where('reference_id', $invoice->id)->count());

        // 3. لا يُسجّل قيد COGS / مخزون لمنع الازدواج مع الصرف التشغيلي للمطبخ
        $entry = JournalEntry::with('details')
            ->where('reference_type', SalesInvoice::class)
            ->where('reference_id', $invoice->id)
            ->firstOrFail();

        $this->assertFalse($entry->details->contains('account_id', $this->cogsAccount->id));
        $this->assertFalse($entry->details->contains('account_id', $this->inventoryAssetAccount->id));
    }

    #[Test]
    public function sales_return_inherits_the_invoice_cost_center_on_its_income_statement_lines(): void
    {
        [$terminal, $shift] = $this->makeTerminalAndShift(PosTerminal::STOCK_MODE_STRICT);
        $branch = CostCenter::create(['code' => 'KRT', 'name' => 'فرع الخرطوم', 'is_active' => true]);
        $terminal->update(['cost_center_id' => $branch->id]);

        [$dish, $dishUnit] = $this->createProductWithUnit(
            'طبق فول مدمس',
            Product::TYPE_COMPOSITE,
            Product::POLICY_NO_STOCK_DEDUCTION,
            15.0,
            $this->pieceUnit
        );

        $invoice = $this->salesInvoiceService->create([
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'auto_post' => true,
            'items' => [
                ['product_id' => $dish->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 2, 'unit_price' => 50],
            ],
        ], $this->adminUser->id);

        $this->assertSame($branch->id, (int) $invoice->cost_center_id);

        // المرتجع بلا مركز صريح يرث مركز فاتورته
        $return = $this->salesReturnService->create([
            'sales_invoice_id' => $invoice->id,
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'items' => [
                [
                    'sales_invoice_item_id' => $invoice->items->first()->id,
                    'product_id' => $dish->id,
                    'unit_id' => $this->pieceUnit->id,
                    'quantity' => 1,
                    'unit_price' => 50,
                    'item_condition' => 'good',
                ],
            ],
        ], $this->adminUser->id);

        $this->assertSame($branch->id, (int) $return->cost_center_id);

        $return = $this->salesReturnService->confirm($return, $this->adminUser->id);
        $return = $this->salesReturnService->post($return, $this->adminUser->id);

        $details = JournalEntry::with('details.account')
            ->where('reference_type', SalesReturn::class)
            ->where('reference_id', $return->id)
            ->firstOrFail()
            ->details;

        $profitLossLines = $details->filter(
            fn ($detail) => in_array($detail->account->type, [AccountType::REVENUE, AccountType::EXPENSE], true)
        );

        $this->assertNotEmpty($profitLossLines);
        foreach ($profitLossLines as $detail) {
            $this->assertSame($branch->id, (int) $detail->cost_center_id);
        }
    }

    #[Test]
    public function terminal_cost_center_is_enforced_on_create_and_update_while_manual_invoices_keep_the_chosen_center(): void
    {
        [$terminal, $shift] = $this->makeTerminalAndShift(PosTerminal::STOCK_MODE_STRICT);
        $khartoum = CostCenter::create(['code' => 'KRT', 'name' => 'فرع الخرطوم', 'is_active' => true]);
        $portSudan = CostCenter::create(['code' => 'PSD', 'name' => 'فرع بورتسودان', 'is_active' => true]);
        $terminal->update(['cost_center_id' => $khartoum->id]);

        [$dish] = $this->createProductWithUnit(
            'طبق فول مدمس',
            Product::TYPE_COMPOSITE,
            Product::POLICY_NO_STOCK_DEDUCTION,
            15.0,
            $this->pieceUnit
        );

        $payload = fn (array $extra = []): array => [
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'currency_id' => $this->currency->id,
            'items' => [
                ['product_id' => $dish->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 1, 'unit_price' => 50],
            ],
            ...$extra,
        ];

        // 1. على وردية نقطة البيع: مركز النقطة يُفرض تلقائياً
        $invoice = $this->salesInvoiceService->create($payload(['shift_id' => $shift->id]), $this->adminUser->id);
        $this->assertSame($khartoum->id, (int) $invoice->cost_center_id);

        // 2. اختيار مركز مخالف لمركز النقطة يُرفض صراحةً (لا يُستبدل بصمت)
        try {
            $this->salesInvoiceService->create(
                $payload(['shift_id' => $shift->id, 'cost_center_id' => $portSudan->id]),
                $this->adminUser->id
            );
            $this->fail('كان يجب رفض مركز مخالف لمركز نقطة البيع.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cost_center_id', $e->errors());
            $this->assertStringContainsString('KRT - فرع الخرطوم', $e->errors()['cost_center_id'][0]);
        }

        // 3. فاتورة يدوية بلا نقطة بيع: المركز المختار يُحترم
        $manual = $this->salesInvoiceService->create($payload(['cost_center_id' => $portSudan->id]), $this->adminUser->id);
        $this->assertSame($portSudan->id, (int) $manual->cost_center_id);

        // 4. التعديل: إعادة إرسال المركز المحفوظ مقبولة، وتغييره لمركز آخر يُرفض بنفس قاعدة الإنشاء
        $invoice = $this->salesInvoiceService->update($invoice, ['cost_center_id' => $khartoum->id], $this->adminUser->id);
        $this->assertSame($khartoum->id, (int) $invoice->cost_center_id);

        $this->expectException(ValidationException::class);
        $this->salesInvoiceService->update($invoice, ['cost_center_id' => $portSudan->id], $this->adminUser->id);
    }

    #[Test]
    public function bom_dish_respects_bom_warehouse_producible_qty_and_allow_bom_negative_mode(): void
    {
        [$terminal, $shift] = $this->makeTerminalAndShift(
            PosTerminal::STOCK_MODE_ALLOW_BOM_NEGATIVE,
            $this->kitchenWarehouse->id
        );

        [$meat, $meatUnit] = $this->createProductWithUnit('لحم مفروم', Product::TYPE_RAW_MATERIAL, Product::POLICY_DIRECT_DEDUCTION, 200.0, $this->kgUnit);
        [$bun, $bunUnit] = $this->createProductWithUnit('خبز برجر', Product::TYPE_RAW_MATERIAL, Product::POLICY_DIRECT_DEDUCTION, 5.0, $this->pieceUnit);
        [$burger, $burgerUnit] = $this->createProductWithUnit('برجر لحم', Product::TYPE_COMPOSITE, Product::POLICY_AUTO_DEDUCT_BOM, 0.0, $this->pieceUnit);
        [$cola, $colaUnit] = $this->createProductWithUnit('علبة كولا', Product::TYPE_STORABLE, Product::POLICY_DIRECT_DEDUCTION, 10.0, $this->pieceUnit);

        $bom = Bom::create([
            'product_id' => $burger->id,
            'product_unit_id' => $burgerUnit->id,
            'code' => 'BOM-BURGER',
            'name' => 'وصفة برجر',
            'quantity' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        $bom->items()->create(['raw_material_id' => $meat->id, 'product_unit_id' => $meatUnit->id, 'quantity' => 0.25, 'waste_percentage' => 0]);
        $bom->items()->create(['raw_material_id' => $bun->id, 'product_unit_id' => $bunUnit->id, 'quantity' => 1, 'waste_percentage' => 0]);

        // رصيد المطبخ يكفي فقط لـ 2 برجر (0.5 كجم لحم، 10 خبز)، ورصيد الصالة للكولا = 0
        ProductStock::create(['warehouse_id' => $this->kitchenWarehouse->id, 'product_id' => $meat->id, 'quantity' => 0.5, 'reserved_quantity' => 0]);
        ProductStock::create(['warehouse_id' => $this->kitchenWarehouse->id, 'product_id' => $bun->id, 'quantity' => 10, 'reserved_quantity' => 0]);

        // 1. الكتالوج يحسب producible_quantity = 2 من مخزن المطبخ
        $catalog = $this->productService->getPosCatalog(
            warehouseId: $terminal->warehouse_id,
            bomWarehouseId: $terminal->getEffectiveBomWarehouseId()
        );
        $catalogBurger = $catalog['products']->firstWhere('id', $burger->id);
        $this->assertSame(2.0, (float) $catalogBurger->producible_quantity);
        $this->assertSame(2.0, (float) $catalogBurger->available_quantity);

        // 2. بيع علبة كولا (جاهز) بدون رصيد يُمنع حتى في وضع allow_bom_negative
        $colaBlocked = false;
        try {
            $this->salesInvoiceService->create([
                'partner_id' => $this->customer->id,
                'warehouse_id' => $this->hallWarehouse->id,
                'shift_id' => $shift->id,
                'currency_id' => $this->currency->id,
                'auto_post' => true,
                'items' => [
                    ['product_id' => $cola->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 1, 'unit_price' => 25],
                ],
            ], $this->adminUser->id);
        } catch (RuntimeException $e) {
            $colaBlocked = true;
        }
        $this->assertTrue($colaBlocked, 'يجب منع بيع الصنف الجاهز بدون رصيد تحت وضع allow_bom_negative');

        // 3. بيع 4 برجر (يتجاوز رصيد اللحم المتاح لـ 2) ينجح في allow_bom_negative ويخصم الخامات من مخزن المطبخ بالسالب
        $invoice = $this->salesInvoiceService->create([
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'auto_post' => true,
            'items' => [
                ['product_id' => $burger->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 4, 'unit_price' => 120],
            ],
        ], $this->adminUser->id);

        $this->assertSame('posted', $invoice->posting_status);
        // لا يوجد أي خصم على البرجر نفسه
        $this->assertSame(0, StockMovement::where('product_id', $burger->id)->count());
        // خُصم اللحم والخبز من مخزن المطبخ (0.5 - 1.0 = -0.5، و 10 - 4 = 6)
        $meatStock = (float) ProductStock::where('warehouse_id', $this->kitchenWarehouse->id)->where('product_id', $meat->id)->sum('quantity');
        $bunStock = (float) ProductStock::where('warehouse_id', $this->kitchenWarehouse->id)->where('product_id', $bun->id)->sum('quantity');
        $this->assertEqualsWithDelta(-0.5, $meatStock, 0.0001);
        $this->assertEqualsWithDelta(6.0, $bunStock, 0.0001);

        // قيد COGS يساوي تكلفة الـ 4 برجر = 4 * (0.25*200 + 1*5) = 220
        $entry = JournalEntry::with('details')
            ->where('reference_type', SalesInvoice::class)
            ->where('reference_id', $invoice->id)
            ->firstOrFail();
        $cogsLine = $entry->details->firstWhere('account_id', $this->cogsAccount->id);
        $this->assertNotNull($cogsLine);
        $this->assertEqualsWithDelta(220.0, (float) $cogsLine->debit, 0.01);

        // 4. مرتجع 1 برجر بحالة damaged (طعام مطبوخ) لا يعيد خامات ولا يعكس COGS ولا ينشئ رصيد للبرجر
        $damagedReturn = $this->salesReturnService->create([
            'sales_invoice_id' => $invoice->id,
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'items' => [
                [
                    'sales_invoice_item_id' => $invoice->items->first()->id,
                    'product_id' => $burger->id,
                    'unit_id' => $this->pieceUnit->id,
                    'quantity' => 1,
                    'unit_price' => 120,
                    'item_condition' => 'damaged',
                ],
            ],
        ], $this->adminUser->id);
        $damagedReturn = $this->salesReturnService->confirm($damagedReturn, $this->adminUser->id);
        $damagedReturn = $this->salesReturnService->post($damagedReturn, $this->adminUser->id);

        $this->assertSame('posted', $damagedReturn->posting_status);
        $this->assertSame(0, StockMovement::where('reference_type', SalesReturn::class)->where('reference_id', $damagedReturn->id)->count());

        // 5. مرتجع 1 برجر بحالة good يعيد مكونات الـ BOM لمخزن المطبخ ولا ينشئ رصيد للبرجر نفسه
        $goodReturn = $this->salesReturnService->create([
            'sales_invoice_id' => $invoice->id,
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'items' => [
                [
                    'sales_invoice_item_id' => $invoice->items->first()->id,
                    'product_id' => $burger->id,
                    'unit_id' => $this->pieceUnit->id,
                    'quantity' => 1,
                    'unit_price' => 120,
                    'item_condition' => 'good',
                ],
            ],
        ], $this->adminUser->id);
        $goodReturn = $this->salesReturnService->confirm($goodReturn, $this->adminUser->id);
        $goodReturn = $this->salesReturnService->post($goodReturn, $this->adminUser->id);

        $this->assertSame(0, StockMovement::where('product_id', $burger->id)->count());
        $meatAfterReturn = (float) ProductStock::where('warehouse_id', $this->kitchenWarehouse->id)->where('product_id', $meat->id)->sum('quantity');
        $bunAfterReturn = (float) ProductStock::where('warehouse_id', $this->kitchenWarehouse->id)->where('product_id', $bun->id)->sum('quantity');
        $this->assertEqualsWithDelta(-0.25, $meatAfterReturn, 0.0001);
        $this->assertEqualsWithDelta(7.0, $bunAfterReturn, 0.0001);
        $this->assertSame('posted', $goodReturn->posting_status);

        // 6. عند تفعيل strict على نفس نقطة البيع يُمنع بيع برجر لعدم توفر رصيد كافٍ من اللحم
        $terminal->update(['settings' => ['stock_enforcement_mode' => PosTerminal::STOCK_MODE_STRICT]]);
        $strictBomBlocked = false;
        try {
            $this->salesInvoiceService->create([
                'partner_id' => $this->customer->id,
                'warehouse_id' => $this->hallWarehouse->id,
                'shift_id' => $shift->id,
                'currency_id' => $this->currency->id,
                'auto_post' => true,
                'items' => [
                    ['product_id' => $burger->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 1, 'unit_price' => 120],
                ],
            ], $this->adminUser->id);
        } catch (RuntimeException $e) {
            $strictBomBlocked = true;
        }
        $this->assertTrue($strictBomBlocked, 'يجب منع بيع وجبة BOM عند نقص خاماتها تحت وضع strict');
    }

    #[Test]
    public function production_order_required_composite_deducts_finished_stock_not_bom(): void
    {
        [, $shift] = $this->makeTerminalAndShift(PosTerminal::STOCK_MODE_STRICT);

        [$flour, $flourUnit] = $this->createProductWithUnit('دقيق', Product::TYPE_RAW_MATERIAL, Product::POLICY_DIRECT_DEDUCTION, 20.0, $this->kgUnit);
        [$cake, $cakeUnit] = $this->createProductWithUnit('قالب كيك جاهز', Product::TYPE_COMPOSITE, Product::POLICY_PRODUCTION_ORDER, 80.0, $this->pieceUnit);

        $bom = Bom::create([
            'product_id' => $cake->id,
            'product_unit_id' => $cakeUnit->id,
            'code' => 'BOM-CAKE',
            'name' => 'وصفة كيك',
            'quantity' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        $bom->items()->create(['raw_material_id' => $flour->id, 'product_unit_id' => $flourUnit->id, 'quantity' => 2, 'waste_percentage' => 0]);

        // تم إنتاج 5 قوالب مسبقاً (الدقيق رصيده 0 لأنه استُهلك في أمر الإنتاج)
        ProductStock::create(['warehouse_id' => $this->hallWarehouse->id, 'product_id' => $cake->id, 'quantity' => 5, 'reserved_quantity' => 0]);

        $invoice = $this->salesInvoiceService->create([
            'partner_id' => $this->customer->id,
            'warehouse_id' => $this->hallWarehouse->id,
            'shift_id' => $shift->id,
            'currency_id' => $this->currency->id,
            'auto_post' => true,
            'items' => [
                ['product_id' => $cake->id, 'unit_id' => $this->pieceUnit->id, 'quantity' => 2, 'unit_price' => 150],
            ],
        ], $this->adminUser->id);

        $this->assertSame('posted', $invoice->posting_status);
        // خُصم من المنتج التام فقط (5 - 2 = 3) ولم يُمس الدقيق أبداً
        $cakeStock = (float) ProductStock::where('warehouse_id', $this->hallWarehouse->id)->where('product_id', $cake->id)->sum('quantity');
        $this->assertEqualsWithDelta(3.0, $cakeStock, 0.0001);
        $this->assertSame(0, StockMovement::where('product_id', $flour->id)->count());
    }
}
