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
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Enums\PartnerTaxTreatment;
use App\Modules\Core\Enums\PartnerType;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Purchasing\Services\PurchasingAccountingService;
use Tests\ApiTestCase;

/**
 * فاتورة الشراء تُحمِّل ما يمس قائمة الدخل منها (الشحن، الخصم المكتسب، المشتريات كمصروف) على مركز تكلفتها،
 * وإلا على مركز تكلفة مستودعها؛ وتبقى حسابات الميزانية (الموردين، المخزون، الضريبة) بلا مركز.
 */
class PurchaseCostCenterTest extends ApiTestCase
{
    protected Currency $currency;
    protected Partner $supplier;
    protected CostCenter $warehouseBranch;
    protected Warehouse $warehouse;

    /** @var array<string, Account> */
    protected array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);

        FiscalYear::create([
            'name'       => 'السنة المالية الحالية',
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $mappings = [
            'purchases_payable'           => ['21101', 'الموردون', AccountType::LIABILITY, AccountNature::Credit],
            'inventory_asset'             => ['11301', 'المخزون', AccountType::ASSET, AccountNature::Debit],
            'inventory_grni'              => ['21105', 'بضاعة مستلمة لم تُفوتر', AccountType::LIABILITY, AccountNature::Credit],
            'purchases_expense'           => ['5201', 'مشتريات مباشرة', AccountType::EXPENSE, AccountNature::Debit],
            'inventory_landed_costs'      => ['5202', 'مصاريف شحن المشتريات', AccountType::EXPENSE, AccountNature::Debit],
            'tax_vat_input'               => ['11501', 'ضريبة المدخلات', AccountType::ASSET, AccountNature::Debit],
            'purchases_discount_received' => ['7201', 'خصم مكتسب', AccountType::REVENUE, AccountNature::Credit],
        ];

        foreach ($mappings as $key => [$code, $name, $type, $nature]) {
            $this->accounts[$key] = Account::create([
                'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature,
                'currency_id' => $this->currency->id, 'is_transactional' => true, 'is_active' => true,
            ]);

            AccountMapping::create(['key' => $key, 'name' => $name, 'account_id' => $this->accounts[$key]->id, 'is_system' => true]);
        }

        $this->supplier = Partner::create([
            'partner_code' => 'SUP-001', 'type' => PartnerType::PERSON, 'name' => 'مورد الاختبار',
            'is_customer' => false, 'is_supplier' => true, 'status' => PartnerStatus::ACTIVE,
            'tax_treatment' => PartnerTaxTreatment::EXEMPT,
        ]);

        $this->warehouseBranch = CostCenter::create(['code' => 'PSD', 'name' => 'فرع بورتسودان', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'name' => 'مستودع بورتسودان', 'code' => 'WH-PSD', 'is_active' => true, 'cost_center_id' => $this->warehouseBranch->id,
        ]);
    }

    public function test_bill_lines_on_income_statement_accounts_take_the_warehouse_cost_center(): void
    {
        $details = $this->postBill(costCenterId: null)->details;

        $this->assertLineCostCenter($details, 'inventory_landed_costs', $this->warehouseBranch->id);
        $this->assertLineCostCenter($details, 'purchases_discount_received', $this->warehouseBranch->id);
        $this->assertLineCostCenter($details, 'purchases_payable', null);
    }

    public function test_explicit_bill_cost_center_overrides_the_warehouse(): void
    {
        $headOffice = CostCenter::create(['code' => 'HQ', 'name' => 'الإدارة العامة', 'is_active' => true]);

        $details = $this->postBill(costCenterId: $headOffice->id)->details;

        $this->assertLineCostCenter($details, 'inventory_landed_costs', $headOffice->id);
        $this->assertLineCostCenter($details, 'purchases_discount_received', $headOffice->id);
        $this->assertLineCostCenter($details, 'purchases_payable', null);
    }

    /**
     * فاتورة بلا بنود: شحن 100 (مصروف) - خصم مكتسب 20 (إيراد) = مستحق للمورد 80
     */
    protected function postBill(?int $costCenterId)
    {
        $bill = PurchaseBill::create([
            'bill_number'     => 'BILL-' . uniqid(),
            'supplier_id'     => $this->supplier->id,
            'warehouse_id'    => $this->warehouse->id,
            'cost_center_id'  => $costCenterId,
            'currency_id'     => $this->currency->id,
            'exchange_rate'   => 1,
            'bill_date'       => now()->format('Y-m-d'),
            'due_date'        => now()->addMonth()->format('Y-m-d'),
            'status'          => 'draft',
            'subtotal'        => 0,
            'discount_amount' => 20,
            'tax_amount'      => 0,
            'shipping_cost'   => 100,
            'total_amount'    => 80,
        ]);

        return app(PurchasingAccountingService::class)->createBillJournalEntry($bill)->load('details');
    }

    protected function assertLineCostCenter($details, string $mappingKey, ?int $expected): void
    {
        $line = $details->firstWhere('account_id', $this->accounts[$mappingKey]->id);

        $this->assertNotNull($line, "لا يوجد سطر للحساب {$mappingKey}");
        $this->assertSame($expected, $line->cost_center_id !== null ? (int) $line->cost_center_id : null, "مركز تكلفة سطر {$mappingKey}");
    }
}
