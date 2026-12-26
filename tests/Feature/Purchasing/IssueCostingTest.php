<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\Reporting\IncomeStatementService;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Purchasing\Models\PurchaseIssue;
use App\Modules\Purchasing\Services\PurchaseIssueService;
use Illuminate\Validation\ValidationException;
use Tests\ApiTestCase;

/**
 * إذن الصرف بمركز تكلفة يُحمّل قيمة المواد عليه، وبدونه يبقى حركة مخزنية فقط كما كان
 */
class IssueCostingTest extends ApiTestCase
{
    protected PurchaseIssueService $service;
    protected Warehouse $warehouse;
    protected CostCenter $project;
    protected Account $inventory;
    protected Account $expense;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->service = app(PurchaseIssueService::class);

        Currency::create(['name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true]);
        FiscalYear::create([
            'name' => 'السنة', 'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'status' => FiscalYearStatus::Open,
        ]);

        $this->inventory = $this->mappedAccount('inventory_asset', '11301', AccountType::ASSET);
        $this->expense = $this->mappedAccount('inventory_issue_expense', '5106', AccountType::EXPENSE);
        $this->warehouse = Warehouse::create(['name' => 'المستودع', 'code' => 'WH-1', 'is_active' => true]);
        $this->project = CostCenter::create(['code' => 'P1', 'name' => 'مشروع الترحيل', 'is_active' => true]);
    }

    public function test_issue_without_cost_center_posts_no_entry_and_keeps_its_cost_as_entered(): void
    {
        $issue = $this->confirmed(null, 5, 100);

        $this->assertNull($issue->journal_entry_id);
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0.0, (float) $issue->items->first()->unit_cost);
    }

    public function test_issue_to_project_takes_product_cost_and_charges_the_project(): void
    {
        $issue = $this->confirmed($this->project->id, 5, 100, factor: 12);

        $this->assertSame(1200.0, (float) $issue->items->first()->unit_cost);
        $this->assertSame(6000.0, (float) $issue->total_cost);
        $this->assertSame(6000.0, $this->expense->getCurrentBalance());
        $this->assertSame(-6000.0, $this->inventory->getCurrentBalance());
        $this->assertSame(-6000.0, $this->projectProfit());
    }

    public function test_editing_an_issued_document_updates_the_same_entry_and_removing_the_project_reverses_it(): void
    {
        $issue = $this->confirmed($this->project->id, 5, 100);
        $entryId = $issue->journal_entry_id;
        $item = $issue->items->first();
        $items = fn (float $quantity): array => [[
            'id' => $item->id, 'product_id' => $item->product_id, 'product_unit_id' => $item->product_unit_id, 'quantity' => $quantity, 'unit_cost' => 100,
        ]];

        $issue = $this->service->update($issue, ['items' => $items(3)], $this->adminUser->id);
        $this->assertSame($entryId, $issue->journal_entry_id);
        $this->assertSame(300.0, $this->expense->getCurrentBalance());

        $issue = $this->service->update($issue, ['cost_center_id' => null], $this->adminUser->id);
        $this->assertNull($issue->journal_entry_id);
        $this->assertSame(0.0, $this->expense->getCurrentBalance());
        $this->assertSame(0.0, $this->projectProfit());
    }

    public function test_editing_quantity_of_an_issued_document_updates_the_stock(): void
    {
        $issue = $this->confirmed(null, 5, 100);
        $item = $issue->items->first();

        $issue = $this->service->update($issue, ['items' => [[
            'id' => $item->id, 'product_id' => $item->product_id, 'product_unit_id' => $item->product_unit_id, 'quantity' => 3,
        ]]], $this->adminUser->id);

        $this->assertSame(3.0, (float) $issue->stockMovements()->sum('quantity'));
    }

    public function test_cancelling_reverses_the_cost(): void
    {
        $issue = $this->service->cancelIssue($this->confirmed($this->project->id, 5, 100), $this->adminUser->id);

        $this->assertNull($issue->journal_entry_id);
        $this->assertSame(0.0, $this->expense->getCurrentBalance());
        $this->assertSame(0.0, $this->inventory->getCurrentBalance());
    }

    public function test_product_without_cost_is_refused_and_nothing_is_issued(): void
    {
        $this->assertThrows(fn () => $this->confirmed($this->project->id, 5, 0), ValidationException::class);

        $this->assertSame('draft', PurchaseIssue::first()->status->value);
        $this->assertDatabaseCount('inventory_stock_movements', 0);
    }

    protected function confirmed(?int $costCenterId, float $quantity, float $costPrice, float $factor = 1): PurchaseIssue
    {
        $product = Product::create([
            'name' => 'أسمنت', 'sku' => 'SKU-' . uniqid(), 'type' => 'storable', 'inventory_policy' => 'standard',
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => $costPrice, 'is_active' => true,
        ]);
        $unit = ProductUnit::create([
            'product_id' => $product->id, 'unit_id' => Unit::create(['name' => 'وحدة' . uniqid(), 'symbol' => 'u', 'is_active' => true])->id,
            'conversion_factor' => $factor, 'is_base_unit' => $factor == 1, 'is_purchase_unit' => true, 'is_sale_unit' => true,
        ]);

        $issue = $this->service->create([
            'warehouse_id' => $this->warehouse->id, 'cost_center_id' => $costCenterId, 'issue_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => $quantity]],
        ], $this->adminUser->id);

        return $this->service->confirmIssue($issue, $this->adminUser->id);
    }

    protected function mappedAccount(string $key, string $code, AccountType $type): Account
    {
        $account = Account::create(['code' => $code, 'name' => $key, 'type' => $type, 'nature' => AccountNature::Debit, 'is_transactional' => true, 'is_active' => true]);
        AccountMapping::create(['key' => $key, 'name' => $key, 'account_id' => $account->id]);

        return $account;
    }

    protected function projectProfit(): float
    {
        return round((float) app(IncomeStatementService::class)->getIncomeStatement(
            now()->startOfYear()->toDateString(), now()->endOfYear()->toDateString(), false, $this->project->id
        )['summary']['net_profit'], 2);
    }
}
