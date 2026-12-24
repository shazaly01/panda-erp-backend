<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\IncomeStatementSection;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * قائمة الدخل حسب مراكز التكلفة: كل مركز يجمع حركات المراكز التابعة له،
 * والحركات بلا مركز تظهر في عمود مستقل، ومجموع الأعمدة يطابق قائمة الدخل العامة.
 */
class IncomeStatementByCostCenterTest extends ApiTestCase
{
    protected Currency $currency;

    /** @var array<string, Account> */
    protected array $accounts = [];

    /** @var array<string, CostCenter> */
    protected array $centers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);

        $this->account('1', 'الأصول', AccountType::ASSET, AccountNature::Debit, false);
        $this->account('1101', 'الخزنة', AccountType::ASSET, AccountNature::Debit, true, '1');
        $this->account('4', 'الإيرادات التشغيلية', AccountType::REVENUE, AccountNature::Credit, false, null, IncomeStatementSection::OperatingRevenue);
        $this->account('4101', 'المبيعات', AccountType::REVENUE, AccountNature::Credit, true, '4');
        $this->account('5', 'تكلفة المبيعات', AccountType::EXPENSE, AccountNature::Debit, false, null, IncomeStatementSection::CostOfSales);
        $this->account('5101', 'تكلفة البضاعة المباعة', AccountType::EXPENSE, AccountNature::Debit, true, '5');
        $this->account('6', 'المصروفات التشغيلية', AccountType::EXPENSE, AccountNature::Debit, false, null, IncomeStatementSection::OperatingExpense);
        $this->account('6101', 'الرواتب', AccountType::EXPENSE, AccountNature::Debit, true, '6');

        $this->center('KRT', 'فرع الخرطوم');
        $this->center('KRT-A', 'معرض الخرطوم', 'KRT');
        $this->center('PSD', 'فرع بورتسودان');
        $this->center('ADM', 'الإدارة العامة'); // بلا حركة: لا يظهر عموده

        $today = now()->format('Y-m-d');

        $this->entry($today, [['1101', 1000, 0, null], ['4101', 0, 1000, 'KRT-A']]);  // مبيعات معرض تابع للخرطوم
        $this->entry($today, [['5101', 300, 0, 'KRT'], ['1101', 0, 300, null]]);     // تكلفة على الخرطوم مباشرة
        $this->entry($today, [['1101', 500, 0, null], ['4101', 0, 500, 'PSD']]);
        $this->entry($today, [['6101', 200, 0, 'PSD'], ['1101', 0, 200, null]]);
        $this->entry($today, [['6101', 100, 0, null], ['1101', 0, 100, null]]);      // رواتب بلا مركز
    }

    public function test_matrix_rolls_up_children_and_reconciles_with_income_statement(): void
    {
        $data = $this->getJson('/api/accounting/reports/income-statement/by-cost-center?' . $this->period())
            ->assertOk()
            ->json('data');

        $krt = "cc_{$this->centers['KRT']->id}";
        $psd = "cc_{$this->centers['PSD']->id}";

        $this->assertSame([$krt, $psd, 'unassigned', 'total'], array_column($data['columns'], 'key'));
        $this->assertTrue($data['has_unassigned']);
        $this->assertTrue(collect($data['columns'])->firstWhere('key', $krt)['has_children']);

        $this->assertEquals(1000, $data['summary'][$krt]['operating_revenue']);
        $this->assertEquals(700, $data['summary'][$krt]['net_profit']);
        $this->assertEquals(300, $data['summary'][$psd]['net_profit']);
        $this->assertEquals(-100, $data['summary']['unassigned']['net_profit']);
        $this->assertEquals(900, $data['summary']['total']['net_profit']);

        $general = $this->getJson('/api/accounting/reports/income-statement?' . $this->period())->json('data.summary');
        $this->assertEquals($general['net_profit'], $data['summary']['total']['net_profit']);

        $expenses = collect($data['sections'])->firstWhere('key', 'operating_expense');
        $salaries = collect($expenses['accounts'])->firstWhere('code', '6101');
        $this->assertEquals(['balance' => 200, 'unassigned' => 100, 'total' => 300], [
            'balance'    => $salaries['balances'][$psd],
            'unassigned' => $salaries['balances']['unassigned'],
            'total'      => $salaries['balances']['total'],
        ]);
        $this->assertEquals(0, $salaries['balances'][$krt]);
    }

    public function test_drill_down_splits_parent_into_direct_and_children(): void
    {
        $data = $this->getJson('/api/accounting/reports/income-statement/by-cost-center?' . $this->period([
            'parent_cost_center_id' => $this->centers['KRT']->id,
        ]))->assertOk()->json('data');

        $child = "cc_{$this->centers['KRT-A']->id}";

        $this->assertSame(['direct', $child, 'total'], array_column($data['columns'], 'key'));
        $this->assertFalse($data['has_unassigned']);
        $this->assertEquals(-300, $data['summary']['direct']['net_profit']);
        $this->assertEquals(1000, $data['summary'][$child]['net_profit']);
        $this->assertEquals(700, $data['summary']['total']['net_profit']);
    }

    public function test_income_statement_filters_by_cost_center_subtree(): void
    {
        $response = $this->getJson('/api/accounting/reports/income-statement?' . $this->period([
            'cost_center_id' => $this->centers['KRT']->id,
        ]))->assertOk();

        $this->assertEquals(1000, $response->json('data.summary.operating_revenue'));
        $this->assertEquals(300, $response->json('data.summary.cost_of_sales'));
        $this->assertEquals(700, $response->json('data.summary.net_profit'));
        $this->assertSame('KRT', $response->json('data.cost_center.code'));
    }

    public function test_account_statement_drill_through_matches_the_matrix_cells(): void
    {
        $statement = fn (array $extra) => $this->getJson('/api/accounting/reports/account-statement?' . $this->period([
            'target_type' => 'account',
            ...$extra,
        ]))->assertOk()->json('data.summary');

        // خلية المبيعات للخرطوم (المركز الأب) = حركة المعرض التابع له
        $krtSales = $statement(['target_id' => $this->accounts['4101']->id, 'cost_center_id' => $this->centers['KRT']->id]);
        $this->assertEquals(1000, $krtSales['total_credit']);

        // خلية الرواتب في عمود "بدون مركز" = السطور غير المحمّلة على أي مركز فقط
        $unassignedSalaries = $statement(['target_id' => $this->accounts['6101']->id, 'without_cost_center' => 1]);
        $this->assertEquals(100, $unassignedSalaries['total_debit']);
        $this->assertEquals(100, $unassignedSalaries['closing_balance']);
    }

    protected function period(array $extra = []): string
    {
        return http_build_query(array_merge([
            'from_date' => now()->startOfYear()->format('Y-m-d'),
            'to_date'   => now()->format('Y-m-d'),
        ], $extra));
    }

    protected function account(
        string $code,
        string $name,
        AccountType $type,
        AccountNature $nature,
        bool $transactional,
        ?string $parentCode = null,
        ?IncomeStatementSection $section = null
    ): Account {
        return $this->accounts[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature,
            'currency_id' => $this->currency->id, 'is_transactional' => $transactional, 'is_active' => true,
            'parent_id' => $parentCode ? $this->accounts[$parentCode]->id : null,
            'income_statement_section' => $section,
        ]);
    }

    protected function center(string $code, string $name, ?string $parentCode = null): CostCenter
    {
        return $this->centers[$code] = CostCenter::create([
            'code' => $code, 'name' => $name, 'is_active' => true,
            'parent_id' => $parentCode ? $this->centers[$parentCode]->id : null,
        ]);
    }

    /**
     * قيد مرحّل يُدرج مباشرة: [[كود الحساب، مدين، دائن، كود مركز التكلفة]]
     *
     * @param array<int, array{0: string, 1: float, 2: float, 3: ?string}> $lines
     */
    protected function entry(string $date, array $lines): void
    {
        $entry = JournalEntry::create([
            'date' => $date, 'description' => 'قيد اختبار مراكز التكلفة', 'currency_id' => $this->currency->id,
            'status' => 'posted', 'source' => 'manual', 'entry_number' => 'CC-' . uniqid(),
        ]);

        foreach ($lines as [$code, $debit, $credit, $centerCode]) {
            DB::table('journal_entry_details')->insert([
                'journal_entry_id' => $entry->id, 'account_id' => $this->accounts[$code]->id,
                'cost_center_id' => $centerCode ? $this->centers[$centerCode]->id : null,
                'debit' => $debit, 'credit' => $credit, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
