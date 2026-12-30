<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Enums\PartnerTaxTreatment;
use App\Modules\Core\Enums\PartnerType;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Purchasing\Enums\BillStatus;
use App\Modules\Purchasing\Enums\PurchaseReturnStatus;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Purchasing\Models\PurchaseReturn;
use App\Modules\Purchasing\Services\PurchaseBillService;
use App\Modules\Purchasing\Services\PurchaseReturnService;
use Spatie\Permission\Models\Permission;
use Tests\ApiTestCase;

/**
 * تعديل وإلغاء مستندات الشراء المرحّلة (الفاتورة ومرتجعها) ينعكس على المخزون والقيد بالبنود الجديدة لا القديمة
 */
class PurchaseBillEditTest extends ApiTestCase
{
    protected PurchaseBillService $service;
    protected Currency $currency;
    protected Warehouse $warehouse;
    protected Partner $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->service = app(PurchaseBillService::class);

        $this->currency = Currency::create(['name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true]);
        FiscalYear::create([
            'name' => 'السنة', 'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'status' => FiscalYearStatus::Open,
        ]);

        foreach ([
            'purchases_payable'           => ['21101', AccountType::LIABILITY, AccountNature::Credit],
            'inventory_asset'             => ['11301', AccountType::ASSET, AccountNature::Debit],
            'inventory_grni'              => ['21105', AccountType::LIABILITY, AccountNature::Credit],
            'purchases_expense'           => ['5201', AccountType::EXPENSE, AccountNature::Debit],
            'inventory_landed_costs'      => ['5202', AccountType::EXPENSE, AccountNature::Debit],
            'tax_vat_input'               => ['11501', AccountType::ASSET, AccountNature::Debit],
            'purchases_discount_received' => ['7201', AccountType::REVENUE, AccountNature::Credit],
        ] as $key => [$code, $type, $nature]) {
            $account = Account::create([
                'code' => $code, 'name' => $key, 'type' => $type, 'nature' => $nature, 'currency_id' => $this->currency->id, 'is_transactional' => true, 'is_active' => true,
            ]);
            AccountMapping::create(['key' => $key, 'name' => $key, 'account_id' => $account->id]);
        }

        $this->warehouse = Warehouse::create(['name' => 'المستودع', 'code' => 'WH-1', 'is_active' => true]);
        $this->supplier = $this->supplier('SUP-001');
    }

    public function test_changing_quantity_and_total_updates_stock_and_entry(): void
    {
        $product = $this->product();
        $bill = $this->posted([$this->line($product, 5, 100)]);

        $this->edit($bill, [$this->line($product, 3, 100, $bill->items->first()->id)]);

        $this->assertSame(3.0, $this->stock($product));
        $this->assertEntry($bill, 300.0);
    }

    public function test_changing_quantity_with_the_same_total_updates_stock(): void
    {
        $product = $this->product();
        $bill = $this->posted([$this->line($product, 5, 100)]);

        $this->edit($bill, [$this->line($product, 10, 50, $bill->items->first()->id)]);

        $this->assertSame(10.0, $this->stock($product));
        $this->assertEntry($bill, 500.0);
    }

    public function test_replacing_a_line_removes_the_old_product_from_stock_and_adds_the_new_one(): void
    {
        [$old, $new] = [$this->product(), $this->product()];
        $bill = $this->posted([$this->line($old, 5, 100)]);

        $this->edit($bill, [$this->line($new, 4, 200)]);

        $this->assertSame(0.0, $this->stock($old));
        $this->assertSame(4.0, $this->stock($new));
        $this->assertEntry($bill, 800.0);
    }

    public function test_changing_the_supplier_moves_the_debt_even_when_the_bill_was_loaded_with_the_old_one(): void
    {
        $product = $this->product();
        $bill = $this->posted([$this->line($product, 5, 100)]);
        $other = $this->supplier('SUP-002');

        $this->service->update(
            $this->service->find($bill->id),
            ['supplier_id' => $other->id] + $this->header() + ['items' => [$this->line($product, 5, 100, $bill->items->first()->id)]],
            $this->adminUser->id
        );

        $credit = $this->entry($bill)->details->firstWhere('credit', '>', 0);
        $this->assertSame($other->id, (int) $credit->party_id);
        $this->assertSame(5.0, $this->stock($product));
    }

    public function test_cancelling_a_posted_bill_removes_its_stock_and_entry(): void
    {
        $product = $this->product();
        $bill = $this->posted([$this->line($product, 5, 100)]);

        $cancelled = $this->service->cancel(PurchaseBill::findOrFail($bill->id), $this->adminUser->id);

        $this->assertSame(BillStatus::CANCELLED, $cancelled->status);
        $this->assertSame(0.0, $this->stock($product));
        $this->assertSame(0, JournalEntry::withTrashed()->where('reference_type', PurchaseBill::class)->where('reference_id', $bill->id)->count());
    }

    public function test_purchase_return_is_posted_edited_and_cancelled(): void
    {
        // مستخدم عادي بصلاحياته، لا مدير يتجاوز السياسة
        foreach (['create', 'post', 'cancel'] as $ability) {
            $this->adminUser->givePermissionTo(Permission::findOrCreate("purchasing.returns.{$ability}", 'api'));
        }
        $product = $this->product();
        $this->posted([$this->line($product, 10, 100)]);
        $header = [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id, 'currency_id' => $this->currency->id, 'return_date' => now()->toDateString(),
        ];

        $id = $this->postJson('/api/purchasing/returns', $header + ['items' => [$this->line($product, 4, 100)]])->assertCreated()->json('data.id');
        $this->postJson("/api/purchasing/returns/{$id}/post")->assertOk()->assertJsonPath('data.status.value', PurchaseReturnStatus::POSTED->value);
        $this->assertSame(6.0, $this->stock($product));
        $this->assertSame([400.0, 600.0], [$this->returnEntryTotal($id), $this->inventoryBalance()]);

        // النسخة المحمّلة بالبنود القديمة لا تعيد كمياتها بعد التعديل
        $service = app(PurchaseReturnService::class);
        $return = $service->find($id);
        $service->update($return, $header + ['items' => [$this->line($product, 1, 100, $return->items->first()->id)]], $this->adminUser->id);
        $this->assertSame(9.0, $this->stock($product));
        $this->assertSame([100.0, 900.0], [$this->returnEntryTotal($id), $this->inventoryBalance()]);

        $this->postJson("/api/purchasing/returns/{$id}/cancel")->assertOk();
        $this->assertSame(10.0, $this->stock($product));
        $this->assertSame([0.0, 1000.0], [$this->returnEntryTotal($id), $this->inventoryBalance()]);
    }

    private function returnEntryTotal(int $returnId): float
    {
        return (float) JournalEntry::with('details')->where('reference_type', PurchaseReturn::class)->where('reference_id', $returnId)->get()->sum(fn (JournalEntry $entry): float => (float) $entry->details->sum('debit'));
    }

    private function inventoryBalance(): float
    {
        return (float) Account::where('code', '11301')->sole()->getCurrentBalance();
    }

    /** @param array<int, array<string, mixed>> $items */
    private function posted(array $items): PurchaseBill
    {
        $bill = $this->service->create($this->header() + ['items' => $items], $this->adminUser->id);
        $this->service->post($bill, $this->adminUser->id);

        return PurchaseBill::with('items')->findOrFail($bill->id);
    }

    /**
     * كما يصل من الشاشة: الفاتورة تُقرأ من القاعدة دون بنودها
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function edit(PurchaseBill $bill, array $items): void
    {
        $this->service->update(PurchaseBill::findOrFail($bill->id), $this->header() + ['items' => $items], $this->adminUser->id);
    }

    private function header(): array
    {
        return [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id, 'currency_id' => $this->currency->id,
            'exchange_rate' => 1, 'bill_date' => now()->toDateString(), 'due_date' => now()->toDateString(),
        ];
    }

    private function line(ProductUnit $unit, float $quantity, float $price, ?int $id = null): array
    {
        return array_filter([
            'id' => $id, 'product_id' => $unit->product_id, 'product_unit_id' => $unit->id, 'quantity' => $quantity, 'unit_price' => $price,
        ]);
    }

    private function product(): ProductUnit
    {
        $product = Product::create([
            'name' => 'صنف', 'sku' => 'SKU-' . uniqid(), 'type' => 'storable', 'inventory_policy' => 'standard',
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => 100, 'is_active' => true,
        ]);

        return ProductUnit::create([
            'product_id' => $product->id, 'unit_id' => Unit::create(['name' => 'وحدة' . uniqid(), 'symbol' => 'u', 'is_active' => true])->id,
            'conversion_factor' => 1, 'is_base_unit' => true, 'is_purchase_unit' => true, 'is_sale_unit' => true,
        ]);
    }

    private function supplier(string $code): Partner
    {
        return Partner::create([
            'partner_code' => $code, 'type' => PartnerType::PERSON, 'name' => "مورد {$code}", 'is_customer' => false, 'is_supplier' => true,
            'status' => PartnerStatus::ACTIVE, 'tax_treatment' => PartnerTaxTreatment::EXEMPT,
        ]);
    }

    private function stock(ProductUnit $unit): float
    {
        return (float) ProductStock::where('product_id', $unit->product_id)->sum('quantity');
    }

    private function entry(PurchaseBill $bill): JournalEntry
    {
        return JournalEntry::with('details')->where('reference_type', PurchaseBill::class)->where('reference_id', $bill->id)->sole();
    }

    private function assertEntry(PurchaseBill $bill, float $amount): void
    {
        $details = $this->entry($bill)->details;

        $this->assertSame($amount, (float) $details->sum('debit'));
        $this->assertSame($amount, (float) $details->sum('credit'));
    }
}
