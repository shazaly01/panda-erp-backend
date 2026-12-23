<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\HR\Enums\DeductionStage;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Enums\SalaryRuleSystemSource;
use App\Modules\HR\Enums\SalaryRuleType;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\ContractSalaryRule;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\PayrollBatch;
use App\Modules\HR\Models\PayrollInput;
use App\Modules\HR\Models\SalaryRule;
use App\Modules\HR\Models\SalaryRuleBracket;
use App\Modules\HR\Models\SalaryStructure;
use App\Modules\HR\Services\LoanService;
use App\Modules\HR\Services\PayrollPostingService;
use App\Modules\HR\Services\PayrollService;
use Exception;
use PHPUnit\Framework\Attributes\Test;
use Tests\ApiTestCase;

class PayrollRegressionAndCycleTest extends ApiTestCase
{
    protected PayrollService $payrollService;
    protected PayrollPostingService $payrollPostingService;
    protected VoucherService $voucherService;
    protected JournalEntryService $journalEntryService;

    protected Currency $currency;
    protected Box $mainBox;
    protected Account $salariesPayableAccount;
    protected Account $basicSalaryAccount;
    protected Account $housingAccount;
    protected Account $transportAccount;
    protected Account $gosiEmpAccount;
    protected Account $gosiCoExpenseAccount;
    protected Account $gosiCoPayableAccount;
    protected Account $taxPayableAccount;
    protected Account $checkupsPayableAccount;
    protected Account $societyPayableAccount;
    protected Account $staffFundPayableAccount;
    protected PayGroup $payGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        $this->payrollService = app(PayrollService::class);
        $this->payrollPostingService = app(PayrollPostingService::class);
        $this->voucherService = app(VoucherService::class);
        $this->journalEntryService = app(JournalEntryService::class);

        $this->currency = Currency::create([
            'name'          => 'جنيه سوداني',
            'code'          => 'SDG',
            'symbol'        => 'SDG',
            'exchange_rate' => 1.0,
            'is_base'       => true,
        ]);

        config(['accounting.default_currency_id' => $this->currency->id]);

        FiscalYear::create([
            'name'       => 'السنة المالية ' . now()->year,
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $this->basicSalaryAccount = $this->createLeafAccount('6101', 'مصروف الرواتب الأساسية', AccountType::EXPENSE, AccountNature::Debit);
        $this->housingAccount = $this->createLeafAccount('6102', 'مصروف بدل السكن', AccountType::EXPENSE, AccountNature::Debit);
        $this->transportAccount = $this->createLeafAccount('6103', 'مصروف بدل النقل', AccountType::EXPENSE, AccountNature::Debit);
        $this->gosiCoExpenseAccount = $this->createLeafAccount('6107', 'مصروف تأمينات حصة الشركة', AccountType::EXPENSE, AccountNature::Debit);

        $this->salariesPayableAccount = $this->createLeafAccount('21301', 'رواتب وأجور مستحقة الدفع', AccountType::LIABILITY, AccountNature::Credit);
        $this->gosiEmpAccount = $this->createLeafAccount('21302', 'التأمينات الاجتماعية - حصة الموظف', AccountType::LIABILITY, AccountNature::Credit);
        $this->gosiCoPayableAccount = $this->createLeafAccount('21303', 'التزامات التأمينات - حصة الشركة', AccountType::LIABILITY, AccountNature::Credit);
        $this->taxPayableAccount = $this->createLeafAccount('21202', 'ضريبة الدخل الشخصي المستقطعة', AccountType::LIABILITY, AccountNature::Credit);
        $this->checkupsPayableAccount = $this->createLeafAccount('21310', 'ذمم الكشوفات', AccountType::LIABILITY, AccountNature::Credit);
        $this->societyPayableAccount = $this->createLeafAccount('21311', 'ذمم الجمعية', AccountType::LIABILITY, AccountNature::Credit);
        $this->staffFundPayableAccount = $this->createLeafAccount('21312', 'ذمم صندوق دعم العاملين', AccountType::LIABILITY, AccountNature::Credit);

        $boxAccount = $this->createLeafAccount('11101', 'الخزينة الرئيسية', AccountType::ASSET, AccountNature::Debit);
        $capitalAccount = $this->createLeafAccount('3101', 'رأس المال', AccountType::EQUITY, AccountNature::Credit);

        $this->mainBox = Box::create([
            'name'        => 'الخزينة الرئيسية',
            'account_id'  => $boxAccount->id,
            'currency_id' => $this->currency->id,
            'is_active'   => true,
        ]);

        // تمويل الخزينة برصيد افتتاحي كافٍ (1,000,000) لتغطية عمليات الصرف في الاختبارات
        $openingEntry = $this->journalEntryService->createEntry(new JournalEntryDto(
            date: now()->startOfYear()->format('Y-m-d'),
            details: [
                new JournalEntryDetailDto(account_id: $boxAccount->id, debit: 1000000, credit: 0, description: 'رصيد افتتاحي للخزينة'),
                new JournalEntryDetailDto(account_id: $capitalAccount->id, debit: 0, credit: 1000000, description: 'رأس المال'),
            ],
            description: 'قيد رصيد افتتاحي للاختبار',
            currency_id: $this->currency->id
        ));
        $this->journalEntryService->postEntry($openingEntry);

        $mappings = [
            'hr_basic_salary'          => ['مصروف الرواتب الأساسية', $this->basicSalaryAccount->id],
            'hr_housing_allowance'     => ['مصروف بدل السكن', $this->housingAccount->id],
            'hr_transport_allowance'   => ['مصروف بدل النقل', $this->transportAccount->id],
            'hr_company_contribution'  => ['مصروف تأمينات حصة الشركة', $this->gosiCoExpenseAccount->id],
            'hr_salaries_payable'      => ['رواتب مستحقة الدفع', $this->salariesPayableAccount->id],
            'hr_gosi_deduction'        => ['التأمينات الاجتماعية حصة الموظف', $this->gosiEmpAccount->id],
            'hr_contributions_payable' => ['التزامات التأمينات حصة الشركة', $this->gosiCoPayableAccount->id],
            'tax_withholding'          => ['ضريبة الدخل الشخصي', $this->taxPayableAccount->id],
            'hr_checkups_payable'      => ['ذمم الكشوفات', $this->checkupsPayableAccount->id],
            'hr_society_payable'       => ['ذمم الجمعية', $this->societyPayableAccount->id],
            'hr_staff_fund_payable'    => ['ذمم صندوق دعم العاملين', $this->staffFundPayableAccount->id],
        ];

        foreach ($mappings as $key => [$name, $accountId]) {
            AccountMapping::updateOrCreate(
                ['key' => $key, 'branch_id' => null],
                ['name' => $name, 'account_id' => $accountId]
            );
        }

        $this->payGroup = PayGroup::create([
            'name'      => 'مجموعة الرواتب الشهرية',
            'frequency' => SalaryFrequency::Monthly,
            'is_active' => true,
        ]);
    }

    protected function createLeafAccount(string $code, string $name, AccountType $type, AccountNature $nature): Account
    {
        return Account::create([
            'code'             => $code,
            'name'             => $name,
            'type'             => $type,
            'nature'           => $nature,
            'currency_id'      => $this->currency->id,
            'level'            => 3,
            'is_transactional' => true,
            'is_active'        => true,
        ]);
    }

    protected int $employeeSeq = 1;

    protected function createEmployee(string $fullName, PaymentMethod $paymentMethod = PaymentMethod::Bank): Employee
    {
        $num = $this->employeeSeq++;

        return Employee::create([
            'full_name'       => $fullName,
            'employee_number' => sprintf('EMP-%04d', $num),
            'join_date'       => now()->startOfYear()->format('Y-m-d'),
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method'  => $paymentMethod,
        ]);
    }

    protected function createPayPeriod(string $name, string $start, string $end): PayPeriod
    {
        return PayPeriod::create([
            'pay_group_id' => $this->payGroup->id,
            'name'         => $name,
            'start_date'   => $start,
            'end_date'     => $end,
            'status'       => 'open',
        ]);
    }

    #[Test]
    public function it_preserves_legacy_payroll_calculation_and_balanced_accrual_journal_entry(): void
    {
        $year = now()->year;
        $janPeriod = $this->createPayPeriod("يناير {$year}", "{$year}-01-01", "{$year}-01-31");

        $basicRule = SalaryRule::create([
            'name'                => 'الراتب الأساسي',
            'code'                => 'BASIC',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_basic_salary',
            'is_active'           => true,
        ]);

        $housingRule = SalaryRule::create([
            'name'                => 'بدل السكن',
            'code'                => 'HOUSING',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Percentage,
            'value'               => 25,
            'percentage_of_code'  => 'BASIC',
            'account_mapping_key' => 'hr_housing_allowance',
            'is_active'           => true,
        ]);

        $transportRule = SalaryRule::create([
            'name'                => 'بدل النقل',
            'code'                => 'TRANS',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 500,
            'account_mapping_key' => 'hr_transport_allowance',
            'is_active'           => true,
        ]);

        $gosiRule = SalaryRule::create([
            'name'                => 'التأمينات الاجتماعية',
            'code'                => 'GOSI',
            'category'            => SalaryRuleCategory::Deduction,
            'type'                => SalaryRuleType::Percentage,
            'value'               => 10,
            'percentage_of_code'  => 'BASIC',
            'account_mapping_key' => 'hr_gosi_deduction',
            'is_active'           => true,
        ]);

        $structure = SalaryStructure::create([
            'name'      => 'هيكل قياسي قديم',
            'is_active' => true,
        ]);
        $structure->rules()->sync([
            $basicRule->id     => ['sequence' => 1],
            $housingRule->id   => ['sequence' => 2],
            $transportRule->id => ['sequence' => 3],
            $gosiRule->id      => ['sequence' => 4],
        ]);

        $employee = $this->createEmployee('خالد محمود علي', PaymentMethod::Bank);

        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 10000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        $employee->load(['contracts.salaryStructure.rules', 'department']);

        // 1. فحص المعاينة: الأساسي 10,000 + السكن 2,500 + النقل 500 = 13,000 | خصم 1,000 | الصافي 12,000
        $preview = $this->payrollService->previewPayslip($employee, $janPeriod, PayrollRunType::Regular);
        $this->assertEquals(13000.00, $preview['totals']['total_allowances']);
        $this->assertEquals(1000.00, $preview['totals']['total_deductions']);
        $this->assertEquals(12000.00, $preview['totals']['net_salary']);
        $this->assertEquals(0.00, $preview['disbursement']['previous_unpaid_balance']);

        // 2. اعتماد المسير وفحص توازن قيد الاستحقاق (13,000 مدين = 13,000 دائن)
        $batch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee]),
            $janPeriod,
            PayrollRunType::Regular,
            "مسير رواتب يناير {$year}"
        );

        $entry = JournalEntry::with('details')->findOrFail($batch->journal_entry_id);
        $this->assertEquals(EntryStatus::Posted, $entry->status);
        $this->assertEquals(13000.00, round((float) $entry->details->sum('debit'), 2));
        $this->assertEquals(13000.00, round((float) $entry->details->sum('credit'), 2));

        $payableLine = $entry->details->firstWhere('account_id', $this->salariesPayableAccount->id);
        $this->assertNotNull($payableLine);
        $this->assertEquals(12000.00, round((float) $payableLine->credit, 2));
        $this->assertEquals((string) $employee->id, (string) $payableLine->party_id);
    }

    #[Test]
    public function it_calculates_progressive_tax_brackets_with_exemption_and_pre_post_net_deductions(): void
    {
        $year = now()->year;
        $janPeriod = $this->createPayPeriod("يناير شرائح {$year}", "{$year}-01-01", "{$year}-01-31");

        $basicRule = SalaryRule::create([
            'name'                => 'الراتب الأساسي',
            'code'                => 'BASIC',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_basic_salary',
            'is_active'           => true,
        ]);

        $taxRule = SalaryRule::create([
            'name'                => 'ضريبة الدخل الشخصي',
            'code'                => 'INCOME_TAX',
            'category'            => SalaryRuleCategory::Deduction,
            'deduction_stage'     => DeductionStage::PreNet,
            'type'                => SalaryRuleType::Bracket,
            'formula_expression'  => 'BASIC',
            'account_mapping_key' => 'tax_withholding',
            'is_active'           => true,
        ]);

        SalaryRuleBracket::create(['salary_rule_id' => $taxRule->id, 'min_amount' => 0, 'max_amount' => 50000, 'rate' => 0, 'fixed_amount' => 0, 'sequence' => 1]);
        SalaryRuleBracket::create(['salary_rule_id' => $taxRule->id, 'min_amount' => 50000, 'max_amount' => 100000, 'rate' => 5, 'fixed_amount' => 0, 'sequence' => 2]);
        SalaryRuleBracket::create(['salary_rule_id' => $taxRule->id, 'min_amount' => 100000, 'max_amount' => null, 'rate' => 10, 'fixed_amount' => 0, 'sequence' => 3]);

        $gosiEmpRule = SalaryRule::create([
            'name'                => 'التأمين الاجتماعي (8%)',
            'code'                => 'GOSI_EMP',
            'category'            => SalaryRuleCategory::Deduction,
            'deduction_stage'     => DeductionStage::PreNet,
            'type'                => SalaryRuleType::Percentage,
            'value'               => 8,
            'percentage_of_code'  => 'BASIC',
            'account_mapping_key' => 'hr_gosi_deduction',
            'is_active'           => true,
        ]);

        $gosiCoRule = SalaryRule::create([
            'name'                       => 'التأمين الاجتماعي حصة المؤسسة (17%)',
            'code'                       => 'GOSI_CO',
            'category'                   => SalaryRuleCategory::CompanyContribution,
            'type'                       => SalaryRuleType::Percentage,
            'value'                      => 17,
            'percentage_of_code'         => 'BASIC',
            'account_mapping_key'        => 'hr_company_contribution',
            'credit_account_mapping_key' => 'hr_contributions_payable',
            'is_active'                  => true,
        ]);

        $checkupsRule = SalaryRule::create([
            'name'                => 'خصم الكشوفات',
            'code'                => 'CHECKUPS',
            'category'            => SalaryRuleCategory::Deduction,
            'deduction_stage'     => DeductionStage::PostNet,
            'type'                => SalaryRuleType::Input,
            'account_mapping_key' => 'hr_checkups_payable',
            'is_active'           => true,
        ]);

        $societyRule = SalaryRule::create([
            'name'                => 'الجمعية',
            'code'                => 'SOCIETY',
            'category'            => SalaryRuleCategory::Deduction,
            'deduction_stage'     => DeductionStage::PostNet,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_society_payable',
            'is_active'           => true,
        ]);

        $staffFundRule = SalaryRule::create([
            'name'                => 'صندوق دعم العاملين',
            'code'                => 'STAFF_FUND',
            'category'            => SalaryRuleCategory::Deduction,
            'deduction_stage'     => DeductionStage::PostNet,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_staff_fund_payable',
            'is_active'           => true,
        ]);

        $structure = SalaryStructure::create([
            'name'      => 'هيكل الموظفين العاديين',
            'is_active' => true,
        ]);
        $structure->rules()->sync([
            $basicRule->id     => ['sequence' => 1],
            $taxRule->id       => ['sequence' => 2],
            $gosiEmpRule->id   => ['sequence' => 3],
            $gosiCoRule->id    => ['sequence' => 4],
            $checkupsRule->id  => ['sequence' => 5],
            $societyRule->id   => ['sequence' => 6],
            $staffFundRule->id => ['sequence' => 7],
        ]);

        // موظف 1: خاضع للضريبة (120,000)
        $taxedEmployee = $this->createEmployee('أحمد محمد', PaymentMethod::Bank);
        $taxedContract = Contract::create([
            'employee_id'         => $taxedEmployee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 120000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        ContractSalaryRule::create(['contract_id' => $taxedContract->id, 'salary_rule_id' => $societyRule->id, 'value' => 5000, 'is_active' => true]);
        ContractSalaryRule::create(['contract_id' => $taxedContract->id, 'salary_rule_id' => $staffFundRule->id, 'value' => 3000, 'is_active' => true]);

        PayrollInput::create([
            'employee_id'    => $taxedEmployee->id,
            'salary_rule_id' => $checkupsRule->id,
            'type'           => 'deduction',
            'amount'         => 2900,
            'date'           => "{$year}-01-15",
            'reason'         => 'كشوفات يناير',
            'is_processed'   => false,
            'created_by'     => $this->adminUser->id,
        ]);

        // موظف 2: تحت حد الإعفاء الضريبي (40,000 <= 50,000)
        $exemptEmployee = $this->createEmployee('عمر حسن', PaymentMethod::Cash);
        Contract::create([
            'employee_id'         => $exemptEmployee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 40000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        $taxedPreview = $this->payrollService->previewPayslip($taxedEmployee->fresh(), $janPeriod, PayrollRunType::Regular);
        $exemptPreview = $this->payrollService->previewPayslip($exemptEmployee->fresh(), $janPeriod, PayrollRunType::Regular);

        // التحقق من أرقام الموظف الخاضع للضريبة:
        // الضريبة = 0 + (50,000 * 5%) + (20,000 * 10%) = 4,500
        // التأمين (8%) = 9,600 | إجمالي pre_net = 14,100 | الـ Net الأول = 105,900
        // خصومات post_net = 2,900 + 5,000 + 3,000 = 10,900 | الصافي النهائي = 95,000
        $taxLine = collect($taxedPreview['lines'])->firstWhere('code', 'INCOME_TAX');
        $this->assertNotNull($taxLine);
        $this->assertEquals(4500.00, $taxLine['amount']);
        $this->assertEquals('pre_net', $taxLine['deduction_stage']);

        $this->assertEquals(14100.00, $taxedPreview['totals']['total_pre_net_deductions']);
        $this->assertEquals(105900.00, $taxedPreview['totals']['net_before_post_deductions']);
        $this->assertEquals(10900.00, $taxedPreview['totals']['total_post_net_deductions']);
        $this->assertEquals(25000.00, $taxedPreview['totals']['total_deductions']);
        $this->assertEquals(95000.00, $taxedPreview['totals']['net_salary']);
        $this->assertEquals(20400.00, $taxedPreview['totals']['total_company_contributions']);

        // التحقق من الموظف المعفى (40,000 <= 50,000): الضريبة = 0
        $exemptTaxLine = collect($exemptPreview['lines'])->firstWhere('code', 'INCOME_TAX');
        $this->assertNull($exemptTaxLine);
        $this->assertEquals(3200.00, $exemptPreview['totals']['total_pre_net_deductions']);
        $this->assertEquals(36800.00, $exemptPreview['totals']['net_before_post_deductions']);
        $this->assertEquals(36800.00, $exemptPreview['totals']['net_salary']);
    }

    #[Test]
    public function it_reads_previous_unpaid_balance_from_accounting_after_manual_mid_month_payment_voucher(): void
    {
        $year = now()->year;
        $janPeriod = $this->createPayPeriod("يناير تراكمي {$year}", "{$year}-01-01", "{$year}-01-31");
        $febPeriod = $this->createPayPeriod("فبراير تراكمي {$year}", "{$year}-02-01", "{$year}-02-28");

        $basicRule = SalaryRule::create([
            'name'                => 'الراتب الأساسي',
            'code'                => 'BASIC',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_basic_salary',
            'is_active'           => true,
        ]);

        $structure = SalaryStructure::create(['name' => 'هيكل أساسي فقط', 'is_active' => true]);
        $structure->rules()->sync([$basicRule->id => ['sequence' => 1]]);

        $employee = $this->createEmployee('أحمد المتراكم', PaymentMethod::Cash);
        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 100000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        // 1. اعتماد وصرف 60,000 فقط من راتب يناير (100,000) => متبقي في المحاسبة وفي القسيمة = 40,000
        $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $janPeriod,
            PayrollRunType::Regular,
            "مسير يناير {$year}",
            null,
            60000.00,
            null,
            null,
            null,
            $this->mainBox->id
        );

        // 2. في منتصف فبراير: المحاسب يصرف 10,000 كاش يدوياً عبر سند صرف من الخزينة على حساب 21301
        $voucher = $this->voucherService->createVoucher([
            'type'          => VoucherType::Payment,
            'date'          => "{$year}-02-15",
            'payee_name'    => $employee->full_name,
            'description'   => 'دفعة نقدية من متأخرات راتب يناير',
            'box_id'        => $this->mainBox->id,
            'currency_id'   => $this->currency->id,
            'exchange_rate' => 1.0,
            'amount'        => 10000.00,
            'details'       => [
                [
                    'account_id'  => $this->salariesPayableAccount->id,
                    'amount'      => 10000.00,
                    'description' => 'سداد جزء من متأخرات راتب يناير',
                    'party_type'  => Employee::class,
                    'party_id'    => (string) $employee->id,
                ],
            ],
        ]);
        $this->voucherService->postVoucher($voucher);

        // 3. عند معاينة راتب فبراير: الرصيد الفعلي للموظف في المحاسبة = 100,000 - 60,000 - 10,000 = 30,000
        $febPreview = $this->payrollService->previewPayslip($employee->fresh(), $febPeriod, PayrollRunType::Regular);

        $this->assertEquals(
            30000.00,
            $febPreview['disbursement']['previous_unpaid_balance'],
            'يجب أن يقرأ النظام الرصيد التراكمي السابق الفعلي من المحاسبة (30,000) بعد خصم سند الصرف اليدوي (10,000).'
        );
    }

    #[Test]
    public function it_blocks_rollback_of_a_payroll_batch_that_has_a_posted_payment_voucher(): void
    {
        $year = now()->year;
        $janPeriod = $this->createPayPeriod("يناير قفل تراجع {$year}", "{$year}-01-01", "{$year}-01-31");

        $basicRule = SalaryRule::create([
            'name'                => 'الراتب الأساسي',
            'code'                => 'BASIC',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 0,
            'account_mapping_key' => 'hr_basic_salary',
            'is_active'           => true,
        ]);

        $structure = SalaryStructure::create(['name' => 'هيكل تراجع', 'is_active' => true]);
        $structure->rules()->sync([$basicRule->id => ['sequence' => 1]]);

        $employee = $this->createEmployee('مصطفى اختبار', PaymentMethod::Cash);
        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 50000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        // 1. اعتماد مسير يناير
        $batch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $janPeriod,
            PayrollRunType::Regular,
            "مسير يناير {$year}"
        );

        // 2. إنشاء وترحيل سند صرف مرتبط بالمسير
        $voucher = $this->voucherService->createVoucher([
            'type'          => VoucherType::Payment,
            'date'          => "{$year}-01-31",
            'payee_name'    => $employee->full_name,
            'description'   => "سند صرف رواتب للمسير {$batch->number}",
            'box_id'        => $this->mainBox->id,
            'currency_id'   => $this->currency->id,
            'exchange_rate' => 1.0,
            'amount'        => 50000.00,
            'details'       => [
                [
                    'account_id'     => $this->salariesPayableAccount->id,
                    'amount'         => 50000.00,
                    'description'    => 'صرف راتب يناير',
                    'party_type'     => Employee::class,
                    'party_id'       => (string) $employee->id,
                    'reference_type' => PayrollBatch::class,
                    'reference_id'   => $batch->id,
                ],
            ],
        ]);
        $this->voucherService->postVoucher($voucher);

        // 3. محاولة التراجع (Rollback) عن المسير رغم وجود سند صرف مرحّل => يجب أن يُرفض برمي Exception
        $this->expectException(Exception::class);

        $this->payrollPostingService->rollbackPayrollBatch(
            $batch->fresh(['payPeriod', 'journalEntry.details', 'disbursementJournalEntry.details', 'payslips']),
            'محاولة تراجع رغم وجود سند صرف مرحّل'
        );
    }

    #[Test]
    public function it_posts_balanced_journal_entry_using_direct_gl_accounts_on_salary_rules_without_mappings(): void
    {
        $year = now()->year;
        $marPeriod = $this->createPayPeriod("مارس ربط مباشر {$year}", "{$year}-03-01", "{$year}-03-31");

        $customDeductionAccount = $this->createLeafAccount('21350', 'ذمم اشتراك مخصص للشركة', AccountType::LIABILITY, AccountNature::Credit);

        $basicRule = SalaryRule::create([
            'name'       => 'الراتب الأساسي (ربط مباشر)',
            'code'       => 'BASIC',
            'category'   => SalaryRuleCategory::Allowance,
            'type'       => SalaryRuleType::Fixed,
            'value'      => 0,
            'account_id' => $this->basicSalaryAccount->id,
            'is_active'  => true,
        ]);

        $customPostDedRule = SalaryRule::create([
            'name'            => 'اشتراك مخصص',
            'code'            => 'CUSTOM_CLUB',
            'category'        => SalaryRuleCategory::Deduction,
            'deduction_stage' => DeductionStage::PostNet,
            'type'            => SalaryRuleType::Fixed,
            'value'           => 2500,
            'account_id'      => $customDeductionAccount->id,
            'is_active'       => true,
        ]);

        $gosiCoDirectRule = SalaryRule::create([
            'name'               => 'مساهمة شركة (ربط مباشر)',
            'code'               => 'GOSI_CO_DIRECT',
            'category'           => SalaryRuleCategory::CompanyContribution,
            'type'               => SalaryRuleType::Percentage,
            'value'              => 10,
            'percentage_of_code' => 'BASIC',
            'account_id'         => $this->gosiCoExpenseAccount->id,
            'credit_account_id'  => $this->gosiCoPayableAccount->id,
            'is_active'          => true,
        ]);

        $structure = SalaryStructure::create(['name' => 'هيكل الربط المباشر', 'is_active' => true]);
        $structure->rules()->sync([
            $basicRule->id         => ['sequence' => 1],
            $customPostDedRule->id => ['sequence' => 2],
            $gosiCoDirectRule->id  => ['sequence' => 3],
        ]);

        $employee = $this->createEmployee('يوسف مباشر', PaymentMethod::Bank);
        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 20000,
            'start_date'          => "{$year}-03-01",
            'is_active'           => true,
        ]);

        $batch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $marPeriod,
            PayrollRunType::Regular,
            "مسير مارس ربط مباشر {$year}"
        );

        $entry = JournalEntry::with('details')->findOrFail($batch->journal_entry_id);
        $this->assertEquals(EntryStatus::Posted, $entry->status);
        // مدين: 20,000 (أساسي) + 2,000 (مساهمة شركة 10%) = 22,000
        // دائن: 2,500 (اشتراك مخصص مباشر) + 2,000 (التزام مساهمة شركة مباشر) + 17,500 (رواتب مستحقة) = 22,000
        $this->assertEquals(22000.00, round((float) $entry->details->sum('debit'), 2));
        $this->assertEquals(22000.00, round((float) $entry->details->sum('credit'), 2));

        $customCreditLine = $entry->details->firstWhere('account_id', $customDeductionAccount->id);
        $this->assertNotNull($customCreditLine);
        $this->assertEquals(2500.00, round((float) $customCreditLine->credit, 2));

        $coPayableLine = $entry->details->firstWhere('account_id', $this->gosiCoPayableAccount->id);
        $this->assertNotNull($coPayableLine);
        $this->assertEquals(2000.00, round((float) $coPayableLine->credit, 2));

        $empPayableLine = $entry->details->firstWhere('account_id', $this->salariesPayableAccount->id);
        $this->assertNotNull($empPayableLine);
        $this->assertEquals(17500.00, round((float) $empPayableLine->credit, 2));
    }

    #[Test]
    public function it_runs_full_loan_lifecycle_with_voucher_disbursement_installment_deductions_and_completion(): void
    {
        $year = now()->year;
        $janPeriod = $this->createPayPeriod("يناير سلفة {$year}", "{$year}-01-01", "{$year}-01-31");
        $febPeriod = $this->createPayPeriod("فبراير سلفة {$year}", "{$year}-02-01", "{$year}-02-28");

        $loansAssetAccount = $this->createLeafAccount('11403', 'سلف وعهد الموظفين', AccountType::ASSET, AccountNature::Debit);
        // تفعيل الدفتر المساعد على حساب السلف: كل سطر عليه يجب أن يحمل الموظف (صرفاً واستقطاعاً)
        $loansAssetAccount->update(['subledger_type' => SubledgerType::EmployeeAdvance]);
        $subledger = app(SubledgerService::class);
        AccountMapping::updateOrCreate(
            ['key' => 'hr_employee_loans', 'branch_id' => null],
            ['name' => 'سلف وعهد الموظفين', 'account_id' => $loansAssetAccount->id]
        );

        $basicRule = SalaryRule::create([
            'name'       => 'الراتب الأساسي',
            'code'       => 'BASIC',
            'category'   => SalaryRuleCategory::Allowance,
            'type'       => SalaryRuleType::Fixed,
            'value'      => 0,
            'account_id' => $this->basicSalaryAccount->id,
            'is_active'  => true,
        ]);

        // بند استقبال أقساط السلف يُنشأ آلياً بهجرة بيانات النظام؛ يكفي توجيهه لحساب السلف المباشر
        $loanDedRule = SalaryRule::where('system_source', SalaryRuleSystemSource::LoanInstallment)->firstOrFail();
        $this->assertEquals(DeductionStage::PostNet, $loanDedRule->deduction_stage);
        $loanDedRule->update([
            'account_id'          => $loansAssetAccount->id,
            'account_mapping_key' => null,
        ]);

        $structure = SalaryStructure::create(['name' => 'هيكل السلف', 'is_active' => true]);
        $structure->rules()->sync([
            $basicRule->id   => ['sequence' => 1],
            $loanDedRule->id => ['sequence' => 2],
        ]);

        $employee = $this->createEmployee('طارق السلف', PaymentMethod::Cash);
        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 30000,
            'start_date'          => "{$year}-01-01",
            'is_active'           => true,
        ]);

        // 1. إنشاء السلفة (10,000 على قسطين 5,000 يناير + 5,000 فبراير)
        $loanService = app(LoanService::class);
        $loan = Loan::create([
            'employee_id'          => $employee->id,
            'amount'               => 10000.00,
            'installments_count'   => 2,
            'deduction_start_date' => "{$year}-01-01",
            'reason'               => 'سلفة اختبار دورة كاملة',
            'status'               => 'pending',
        ]);

        // 2. اعتماد السلفة وتوليد قسطين متساويين
        $loan = $loanService->approveLoan($loan, (int) $this->adminUser->id);
        $this->assertEquals('approved', $loan->status);
        $this->assertEquals(2, $loan->installments()->count());

        // 3. صرف السلفة تلقائياً من الخزينة => يُنشأ ويرحّل سند صرف على 11403 وتتحول لـ paid_to_employee
        $loan = $loanService->markAsPaid($loan, [
            'box_id'       => $this->mainBox->id,
            'payment_date' => "{$year}-01-05",
        ]);
        $this->assertEquals('paid_to_employee', $loan->status);
        $this->assertNotNull($loan->voucher_id);

        $voucher = Voucher::findOrFail($loan->voucher_id);
        $this->assertEquals(VoucherStatus::Posted, $voucher->status);
        $this->assertEquals(10000.00, round((float) $voucher->amount, 2));
        $this->assertEquals(10000.0, $subledger->balance(SubledgerType::EmployeeAdvance, $employee->id));

        // 4. اعتماد مسير يناير => يُخصم قسط 5,000 (الصافي 25,000) وتظل السلفة paid_to_employee
        $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $janPeriod,
            PayrollRunType::Regular,
            "مسير يناير سلفة {$year}"
        );
        $loan->refresh();
        $this->assertEquals('paid_to_employee', $loan->status);
        $this->assertEquals(1, $loan->installments()->where('status', 'deducted')->count());
        $this->assertEquals(5000.0, $subledger->balance(SubledgerType::EmployeeAdvance, $employee->id), 'قسط يناير يجب أن يُخفض رصيد سلفة الموظف نفسه.');

        // 5. منع إلغاء ترحيل سند صرف السلفة بعد خصم القسط الأول في الرواتب
        $blocked = false;
        try {
            $this->voucherService->unpostVoucher($voucher->fresh());
        } catch (Exception) {
            $blocked = true;
        }
        $this->assertTrue($blocked, 'يجب منع إلغاء ترحيل سند صرف السلفة بعد خصم قسطها في مسير الرواتب.');

        // 6. اعتماد مسير فبراير => يُخصم القسط الثاني وتتحول السلفة تلقائياً إلى completed
        $febBatch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $febPeriod,
            PayrollRunType::Regular,
            "مسير فبراير سلفة {$year}"
        );
        $loan->refresh();
        $this->assertEquals('completed', $loan->status);
        $this->assertEquals(2, $loan->installments()->where('status', 'deducted')->count());
        $this->assertEquals(0.0, $subledger->balance(SubledgerType::EmployeeAdvance, $employee->id));

        // 7. التراجع عن مسير فبراير => تعود السلفة تلقائياً من completed إلى paid_to_employee
        $this->payrollPostingService->rollbackPayrollBatch($febBatch->fresh(['payPeriod', 'journalEntry.details', 'payslips']), 'اختبار إعادة فتح السلفة');
        $loan->refresh();
        $this->assertEquals('paid_to_employee', $loan->status);
        $this->assertEquals(1, $loan->installments()->where('status', 'pending')->count());
        $this->assertEquals(5000.0, $subledger->balance(SubledgerType::EmployeeAdvance, $employee->id));
    }
}
