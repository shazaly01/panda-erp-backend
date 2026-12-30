<?php

declare(strict_types=1);

namespace Tests\Feature\Kitchen;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Enums\PartnerTaxTreatment;
use App\Modules\Core\Enums\PartnerType;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\Bom;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Kitchen\Database\Seeders\KitchenPermissionsSeeder;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Services\HandoverService;
use App\Modules\Kitchen\Services\KitchenLedger;
use App\Modules\Kitchen\Services\KitchenReportService;
use App\Modules\Kitchen\Services\KitchenSectionService;
use App\Modules\Purchasing\Models\PurchaseIssue;
use App\Modules\Purchasing\Services\PurchaseIssueService;
use App\Modules\Sales\Models\PosShift;
use App\Modules\Sales\Models\PosTable;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

/**
 * مطعم وسوبرماركت، كلٌّ مركز تكلفة. قسم الشاورما: لحم 100 للكيلو، والوجبة 0.2 كيلو.
 */
abstract class KitchenTestCase extends ApiTestCase
{
    protected CostCenter $restaurant;
    protected CostCenter $market;
    protected Warehouse $warehouse;
    protected Partner $customer;
    protected Category $shawarmaCategory;
    protected Product $meat;
    protected Product $shawarma;
    protected Product $cola;
    protected KitchenSection $section;
    protected Cook $ahmed;
    protected Cook $salim;
    protected PosShift $posShift;
    /** @var array<string, Account> */
    protected array $accounts = [];
    protected Unit $kg;
    protected Unit $piece;

    protected function setUp(): void
    {
        parent::setUp();

        config(['kitchen.enabled' => true]);
        $this->travelTo(now()->startOfYear()->addMonths(5)->setTime(9, 0));
        $this->adminUser->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
        $this->adminUser->update(['stock_control' => true]);
        $this->actingAsAdmin();
        (new KitchenPermissionsSeeder())->run();

        Currency::create(['code' => 'SDG', 'name' => 'جنيه', 'symbol' => 'ج.س', 'exchange_rate' => 1, 'is_base' => true, 'is_active' => true]);
        FiscalYear::create(['name' => 'FY', 'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'status' => FiscalYearStatus::Open]);
        $this->seedAccounts();

        $this->restaurant = CostCenter::create(['code' => 'REST', 'name' => 'المطعم', 'is_active' => true]);
        $this->market = CostCenter::create(['code' => 'MRKT', 'name' => 'السوبرماركت', 'is_active' => true]);
        $this->warehouse = Warehouse::create(['name' => 'المخزن الرئيسي', 'code' => 'WH-1', 'is_active' => true]);
        $this->customer = Partner::create([
            'partner_code' => 'CUS-1', 'type' => PartnerType::PERSON, 'name' => 'عميل نقدي', 'is_customer' => true, 'is_supplier' => false,
            'status' => PartnerStatus::ACTIVE, 'tax_treatment' => PartnerTaxTreatment::EXEMPT,
        ]);

        $this->kg = Unit::create(['name' => 'كيلو', 'symbol' => 'kg', 'is_active' => true]);
        $this->piece = Unit::create(['name' => 'حبة', 'symbol' => 'pc', 'is_active' => true]);
        $meals = Category::create(['name' => 'الوجبات', 'code' => 'MEALS', 'is_active' => true]);
        $this->shawarmaCategory = Category::create(['name' => 'الشاورما', 'code' => 'SHW', 'parent_id' => $meals->id, 'is_active' => true]);

        $this->meat = $this->product('لحم', Product::TYPE_RAW_MATERIAL, Product::POLICY_DIRECT_DEDUCTION, 100, $this->kg);
        $this->shawarma = $this->product('شاورما', Product::TYPE_COMPOSITE, Product::POLICY_AUTO_DEDUCT_BOM, 0, $this->piece, $this->shawarmaCategory->id);
        $this->cola = $this->product('كولا', Product::TYPE_STORABLE, Product::POLICY_DIRECT_DEDUCTION, 5, $this->piece, $this->shawarmaCategory->id);
        $this->recipe($this->shawarma, [[$this->meat, 0.2]]);
        $this->stock($this->meat, 100);
        $this->stock($this->cola, 50);

        $this->section = app(KitchenSectionService::class)->create([
            'name' => 'الشاورما', 'cost_center_id' => $this->restaurant->id, 'tolerance_percent' => 1, 'sell_category_ids' => [$meals->id],
        ], $this->adminUser->id);
        $this->ahmed = Cook::create(['name' => 'أحمد', 'section_id' => $this->section->id, 'is_active' => true]);
        $this->salim = Cook::create(['name' => 'سالم', 'section_id' => $this->section->id, 'is_active' => true]);

        $terminal = PosTerminal::create([
            'code' => 'POS-1', 'name' => 'كاشير المطعم', 'warehouse_id' => $this->warehouse->id, 'cost_center_id' => $this->restaurant->id,
            'default_partner_id' => $this->customer->id, 'ui_mode' => PosTerminal::UI_MODE_TOUCH_MENU,
            'settings' => ['stock_enforcement_mode' => PosTerminal::STOCK_MODE_STRICT], 'is_active' => true,
        ]);
        $this->posShift = PosShift::create([
            'shift_number' => 'SH-1', 'pos_terminal_id' => $terminal->id, 'user_id' => $this->adminUser->id,
            'warehouse_id' => $this->warehouse->id, 'status' => 'open', 'opening_cash' => 0,
        ]);
    }

    protected function seedAccounts(): void
    {
        Account::create(['code' => '5', 'name' => 'تكلفة المبيعات', 'type' => AccountType::EXPENSE, 'nature' => AccountNature::Debit, 'is_transactional' => false, 'is_active' => true, 'level' => 1]);

        foreach ([
            'sales_receivables'      => ['11201', AccountType::ASSET, AccountNature::Debit],
            'inventory_asset'        => ['11301', AccountType::ASSET, AccountNature::Debit],
            'tax_vat_output'         => ['21201', AccountType::LIABILITY, AccountNature::Credit],
            'sales_revenue'          => ['4101', AccountType::REVENUE, AccountNature::Credit],
            'sales_returns'          => ['4102', AccountType::REVENUE, AccountNature::Debit],
            'sales_discount_allowed' => ['4103', AccountType::REVENUE, AccountNature::Debit],
            'sales_cogs'             => ['8101', AccountType::EXPENSE, AccountNature::Debit],
        ] as $key => [$code, $type, $nature]) {
            $this->accounts[$key] = Account::create(['code' => $code, 'name' => $key, 'type' => $type, 'nature' => $nature, 'is_transactional' => true, 'is_active' => true]);
            AccountMapping::create(['key' => $key, 'name' => $key, 'account_id' => $this->accounts[$key]->id, 'is_system' => true]);
        }
    }

    protected function product(string $name, string $type, string $policy, float $cost, Unit $unit, ?int $categoryId = null): Product
    {
        $product = Product::create([
            'category_id' => $categoryId ?? $this->shawarmaCategory->id, 'name' => $name, 'sku' => 'SKU-' . uniqid(), 'type' => $type, 'inventory_policy' => $policy,
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => $cost, 'is_active' => true,
            'can_be_sold' => $type !== Product::TYPE_RAW_MATERIAL, 'can_be_purchased' => true,
        ]);
        ProductUnit::create(['product_id' => $product->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_base_unit' => true, 'is_purchase_unit' => true, 'is_sale_unit' => true]);

        return $product;
    }

    /**
     * @param list<array{0: Product, 1: float}> $materials
     */
    protected function recipe(Product $dish, array $materials): Bom
    {
        $bom = Bom::create([
            'product_id' => $dish->id, 'product_unit_id' => $dish->units()->value('id'), 'code' => 'BOM-' . uniqid(), 'name' => $dish->name,
            'quantity' => 1, 'is_default' => true, 'is_active' => true,
        ]);
        foreach ($materials as [$material, $quantity]) {
            $bom->items()->create(['raw_material_id' => $material->id, 'product_unit_id' => $material->units()->value('id'), 'quantity' => $quantity, 'waste_percentage' => 0]);
        }

        return $bom;
    }

    protected function stock(Product $product, float $quantity): void
    {
        ProductStock::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $product->id, 'quantity' => $quantity, 'reserved_quantity' => 0]);
    }

    protected function warehouseStock(Product $product): float
    {
        return round((float) ProductStock::where('warehouse_id', $this->warehouse->id)->where('product_id', $product->id)->sum('quantity'), 4);
    }

    protected function issue(float $quantity, ?Product $product = null, ?int $sectionId = null): PurchaseIssue
    {
        $product ??= $this->meat;
        $service = app(PurchaseIssueService::class);
        $issue = $service->create([
            'warehouse_id' => $this->warehouse->id, 'kitchen_section_id' => $sectionId ?? $this->section->id, 'issue_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'product_unit_id' => $product->units()->value('id'), 'quantity' => $quantity]],
        ], $this->adminUser->id);

        return $service->confirmIssue($issue, $this->adminUser->id);
    }

    protected function sell(float $quantity, ?Product $product = null, array $extra = []): SalesInvoice
    {
        $product ??= $this->shawarma;
        $this->travel(1)->minutes();

        return app(SalesInvoiceService::class)->create([
            'partner_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'shift_id' => $this->posShift->id, 'auto_post' => true,
            'items' => [['product_id' => $product->id, 'unit_id' => $product->units()->value('unit_id'), 'quantity' => $quantity, 'unit_price' => 50]],
            ...$extra,
        ], $this->adminUser->id);
    }

    protected function table(string $name = 'طاولة 1'): PosTable
    {
        return PosTable::create(['pos_terminal_id' => $this->posShift->pos_terminal_id, 'name' => $name, 'is_active' => true]);
    }

    /**
     * @param array<int, float|null> $counts معرّف المادة => الباقي
     */
    protected function handover(?Cook $cook, array $counts = [], ?KitchenSection $section = null): array
    {
        $this->travel(1)->minutes();
        $result = app(HandoverService::class)->handover($section ?? $this->section->fresh(), [
            'cook_id' => $cook?->id,
            'counts'  => array_map(fn (int $id, ?float $quantity): array => ['product_id' => $id, 'quantity' => $quantity], array_keys($counts), $counts),
        ], $this->adminUser->id);
        $this->travel(1)->minutes();

        return $result;
    }

    protected function line(int $shiftId, ?Product $product = null): array
    {
        return app(KitchenLedger::class)->linesByShift([$shiftId])[$shiftId][($product ?? $this->meat)->id];
    }

    protected function remaining(?Product $product = null): float
    {
        return app(KitchenLedger::class)->stock($this->section->id)[($product ?? $this->meat)->id] ?? 0.0;
    }

    protected function reports(): KitchenReportService
    {
        return app(KitchenReportService::class);
    }

    protected function expense(): float
    {
        return round((float) Account::findOrFail($this->section->expense_account_id)->getCurrentBalance(), 2);
    }

    protected function balance(string $key): float
    {
        return round((float) $this->accounts[$key]->getCurrentBalance(), 2);
    }
}
