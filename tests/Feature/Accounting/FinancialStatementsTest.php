<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\IncomeStatementSection;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * التقارير المالية الثلاثة (ميزان المراجعة، الميزانية، قائمة الدخل) تُجمّع الشجرة من مرجع واحد:
 * رصيد الحساب = قيوده المباشرة + أبناؤه، حتى لو كان الحساب الأب مُعلَّماً كتفصيلي.
 */
class FinancialStatementsTest extends ApiTestCase
{
    protected Currency $currency;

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

        // الأصول: حساب الصندوق الأب مُعلَّم كتفصيلي وله ابن (كما يولّده نظام الخزائن)
        $this->account('1', 'الأصول', AccountType::ASSET, AccountNature::Debit, false);
        $this->account('11101', 'النقدية بالصناديق', AccountType::ASSET, AccountNature::Debit, true, '1');
        $this->account('11101001', 'الخزنة الرئيسية', AccountType::ASSET, AccountNature::Debit, true, '11101');

        $this->account('3', 'حقوق الملكية', AccountType::EQUITY, AccountNature::Credit, false);
        $this->account('3101', 'رأس المال', AccountType::EQUITY, AccountNature::Credit, true, '3');

        $this->account('4', 'الإيرادات التشغيلية', AccountType::REVENUE, AccountNature::Credit, false, null, IncomeStatementSection::OperatingRevenue);
        $this->account('4101', 'المبيعات', AccountType::REVENUE, AccountNature::Credit, true, '4');

        $this->account('5', 'تكلفة المبيعات', AccountType::EXPENSE, AccountNature::Debit, false, null, IncomeStatementSection::CostOfSales);
        $this->account('5101', 'تكلفة البضاعة المباعة', AccountType::EXPENSE, AccountNature::Debit, true, '5');

        // جذر مصروفات بلا قسم: يُصنَّف تشغيلياً حسب نوعه
        $this->account('6', 'المصروفات', AccountType::EXPENSE, AccountNature::Debit, false);
        $this->account('6101', 'الرواتب', AccountType::EXPENSE, AccountNature::Debit, true, '6');

        $this->account('7', 'إيرادات أخرى', AccountType::REVENUE, AccountNature::Credit, false, null, IncomeStatementSection::OtherRevenue);
        $this->account('7101', 'إيراد إيجار', AccountType::REVENUE, AccountNature::Credit, true, '7');

        $today = now()->format('Y-m-d');
        $lastYear = now()->subYear()->format('Y-m-d');

        $this->entry($today, ['11101001' => [400, 0], '3101' => [0, 400]]);                         // رأس المال
        $this->entry($today, ['11101' => [1050, 0], '4101' => [0, 1000], '7101' => [0, 50]]);        // إيرادات السنة
        $this->entry($today, ['5101' => [300, 0], '6101' => [150, 0], '11101001' => [0, 450]]);      // مصروفات السنة
        $this->entry($lastYear, ['11101001' => [80, 0], '4101' => [0, 80]]);                         // ربح سنة سابقة غير مرحّل
    }

    public function test_trial_balance_rolls_up_children_of_transactional_parent(): void
    {
        $response = $this->getJson('/api/accounting/reports/trial-balance?as_of_date=' . now()->format('Y-m-d'))->assertOk();

        $rows = collect($response->json('data.accounts'))->keyBy('code');

        $this->assertEquals(1080, $rows['1']['balance']);
        $this->assertEquals(1080, $rows['11101']['balance']);
        $this->assertSame(3, $rows['11101001']['depth']);
        $this->assertTrue($response->json('data.summary.is_balanced'));

        // مجموع الجذور يطابق المجاميع الكبرى للميزان
        $roots = $rows->where('depth', 1);
        $this->assertEquals($response->json('data.summary.total_debit'), $roots->sum('debit'));
        $this->assertEquals($response->json('data.summary.total_credit'), $roots->sum('credit'));
    }

    public function test_balance_sheet_tree_matches_totals_and_splits_profit_by_fiscal_year(): void
    {
        $response = $this->getJson('/api/accounting/reports/balance-sheet?as_of_date=' . now()->format('Y-m-d'))->assertOk();

        $assets = collect($response->json('data.assets'))->keyBy('code');

        $this->assertEquals(1080, $response->json('data.summary.total_assets'));
        $this->assertEquals(1080, $assets['1']['balance']);
        $this->assertEquals(30, $assets['11101001']['balance']);

        $this->assertEquals(680, $response->json('data.summary.net_profit'));
        $this->assertEquals(600, $response->json('data.summary.current_year_profit'));
        $this->assertEquals(80, $response->json('data.summary.prior_years_profit'));
        $this->assertSame(now()->startOfYear()->format('Y-m-d'), $response->json('data.summary.current_year_start'));
        $this->assertTrue($response->json('data.summary.is_balanced'));
    }

    public function test_income_statement_builds_multi_step_sections_with_inheritance_and_fallback(): void
    {
        $response = $this->getJson('/api/accounting/reports/income-statement?' . http_build_query([
            'from_date' => now()->startOfYear()->format('Y-m-d'),
            'to_date'   => now()->format('Y-m-d'),
        ]))->assertOk();

        $summary = $response->json('data.summary');

        $this->assertEquals(1000, $summary['operating_revenue']);
        $this->assertEquals(300, $summary['cost_of_sales']);
        $this->assertEquals(700, $summary['gross_profit']);
        $this->assertEquals(150, $summary['operating_expenses']); // جذر بلا قسم ← مصروف تشغيلي
        $this->assertEquals(550, $summary['operating_profit']);
        $this->assertEquals(50, $summary['other_revenue']);
        $this->assertEquals(600, $summary['net_profit']);

        // الابن يرث قسم جده، فيظهر تحت الإيرادات التشغيلية مع أبيه
        $operating = collect($response->json('data.sections'))->firstWhere('key', 'operating_revenue');
        $this->assertSame(['4', '4101'], array_column($operating['accounts'], 'code'));
    }

    public function test_income_statement_section_must_match_account_type(): void
    {
        $this->actingAsAccountant();

        $this->postJson('/api/accounting/accounts', [
            'code'                     => '6201',
            'name'                     => 'مصروف بقسم إيراد',
            'type'                     => AccountType::EXPENSE->value,
            'nature'                   => AccountNature::Debit->value,
            'parent_id'                => $this->accounts['6']->id,
            'is_transactional'         => true,
            'income_statement_section' => IncomeStatementSection::OperatingRevenue->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('income_statement_section');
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

    /**
     * قيد مرحّل يُدرج مباشرة: [كود الحساب => [مدين، دائن]]
     *
     * @param array<string, array{0: float, 1: float}> $lines
     */
    protected function entry(string $date, array $lines): void
    {
        $entry = JournalEntry::create([
            'date' => $date, 'description' => 'قيد اختبار التقارير', 'currency_id' => $this->currency->id,
            'status' => 'posted', 'source' => 'manual', 'entry_number' => 'FS-' . uniqid(),
        ]);

        foreach ($lines as $code => [$debit, $credit]) {
            DB::table('journal_entry_details')->insert([
                'journal_entry_id' => $entry->id, 'account_id' => $this->accounts[$code]->id,
                'debit' => $debit, 'credit' => $credit, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
