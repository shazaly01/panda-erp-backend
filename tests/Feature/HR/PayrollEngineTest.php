<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Models\User;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\HR\Database\Seeders\SalaryRulesSeeder;
use App\Modules\HR\Database\Seeders\SalaryStructureSeeder;
use App\Modules\HR\Enums\DepartmentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Enums\SalaryRuleSystemSource;
use App\Modules\HR\Enums\SalaryRuleType;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\PayrollInput;
use App\Modules\HR\Models\SalaryRule;
use App\Modules\HR\Models\SalaryStructure;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use App\Modules\HR\Services\DisciplinaryEngineService;
use App\Modules\HR\Services\EmployeeActionService;
use App\Modules\HR\Services\PayrollPostingService;
use App\Modules\HR\Services\PayrollService;
use Exception;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

/**
 * اختبارات رحلة المبالغ المتغيرة في مسير الرواتب بالهيكل القياسي المزروع:
 * التوجيه الصريح لمصادر النظام، الاستهلاك الفعلي عند الترحيل، الترحيل التلقائي للمتأخرات، ومنع الضياع الصامت.
 */
class PayrollEngineTest extends ApiTestCase
{
    protected PayrollService $payrollService;
    protected PayrollPostingService $payrollPostingService;
    protected Currency $currency;
    protected PayGroup $payGroup;
    protected SalaryStructure $structure;
    protected Account $penaltiesIncomeAccount;
    protected Account $salariesPayableAccount;
    protected int $year;
    protected int $employeeSeq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        $this->payrollService = app(PayrollService::class);
        $this->payrollPostingService = app(PayrollPostingService::class);
        $this->year = (int) now()->year;

        $this->currency = Currency::create([
            'name'          => 'جنيه سوداني',
            'code'          => 'SDG',
            'symbol'        => 'SDG',
            'exchange_rate' => 1.0,
            'is_base'       => true,
        ]);
        config(['accounting.default_currency_id' => $this->currency->id]);

        FiscalYear::create([
            'name'       => 'السنة المالية ' . $this->year,
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $this->salariesPayableAccount = $this->createLeafAccount('21301', 'رواتب مستحقة', AccountType::LIABILITY, AccountNature::Credit);
        $this->penaltiesIncomeAccount = $this->createLeafAccount('7105', 'إيرادات الجزاءات', AccountType::REVENUE, AccountNature::Credit);

        $mappings = [
            'hr_basic_salary'             => $this->createLeafAccount('6101', 'مصروف الأساسي', AccountType::EXPENSE, AccountNature::Debit),
            'hr_housing_allowance'        => $this->createLeafAccount('6102', 'مصروف السكن', AccountType::EXPENSE, AccountNature::Debit),
            'hr_transport_allowance'      => $this->createLeafAccount('6103', 'مصروف النقل', AccountType::EXPENSE, AccountNature::Debit),
            'hr_other_allowances'         => $this->createLeafAccount('6110', 'بدلات أخرى', AccountType::EXPENSE, AccountNature::Debit),
            'hr_gosi_deduction'           => $this->createLeafAccount('21302', 'تأمينات الموظف', AccountType::LIABILITY, AccountNature::Credit),
            'hr_other_deductions_payable' => $this->createLeafAccount('21304', 'استقطاعات أخرى', AccountType::LIABILITY, AccountNature::Credit),
            'hr_employee_loans'           => $this->createLeafAccount('11403', 'سلف الموظفين', AccountType::ASSET, AccountNature::Debit),
            'hr_penalties_income'         => $this->penaltiesIncomeAccount,
            'hr_salaries_payable'         => $this->salariesPayableAccount,
        ];

        foreach ($mappings as $key => $account) {
            AccountMapping::updateOrCreate(
                ['key' => $key, 'branch_id' => null],
                ['name' => $account->name, 'account_id' => $account->id]
            );
        }

        $this->seed(SalaryRulesSeeder::class);
        $this->seed(SalaryStructureSeeder::class);

        $this->structure = SalaryStructure::where('name', 'هيكل الراتب القياسي')->firstOrFail();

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

    /**
     * موظف براتب أساسي 30,000 على الهيكل القياسي (أجر اليوم = 1,000 بسياسة 30 يوماً)
     * الأساسي 30,000 + السكن 7,500 + النقل 500 = 38,000 | التأمينات (30,000 + 7,500) × 10% = 3,750 | الصافي 34,250
     */
    protected function createEmployeeOnStandardStructure(string $fullName): Employee
    {
        $employee = Employee::create([
            'full_name'       => $fullName,
            'employee_number' => sprintf('EMP-T%04d', $this->employeeSeq++),
            'join_date'       => "{$this->year}-01-01",
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method'  => PaymentMethod::Bank,
        ]);

        Contract::create([
            'employee_id'         => $employee->id,
            'salary_structure_id' => $this->structure->id,
            'pay_group_id'        => $this->payGroup->id,
            'basic_salary'        => 30000,
            'start_date'          => "{$this->year}-01-01",
            'is_active'           => true,
        ]);

        return $employee->fresh();
    }

    protected function createPayPeriod(int $month): PayPeriod
    {
        $start = sprintf('%d-%02d-01', $this->year, $month);

        return PayPeriod::create([
            'pay_group_id' => $this->payGroup->id,
            'name'         => "فترة {$month}/{$this->year}",
            'start_date'   => $start,
            'end_date'     => date('Y-m-t', strtotime($start)),
            'status'       => 'open',
        ]);
    }

    protected function createPenaltyInput(Employee $employee, float $amount, string $date): PayrollInput
    {
        return PayrollInput::create([
            'employee_id'  => $employee->id,
            'type'         => 'penalty',
            'amount'       => $amount,
            'date'         => $date,
            'reason'       => 'جزاء اختبار',
            'is_processed' => false,
            'created_by'   => $this->adminUser->id,
        ]);
    }

    protected function lineAmount(array $preview, string $code): ?float
    {
        $line = collect($preview['lines'])->firstWhere('code', $code);

        return $line !== null ? (float) $line['amount'] : null;
    }

    #[Test]
    public function it_deducts_an_approved_disciplinary_penalty_through_the_bound_rule_and_marks_it_processed_on_posting(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف الجزاء التأديبي');

        $violationType = ViolationType::create([
            'name'              => 'مخالفة تعليمات العمل',
            'code'              => 'TEST_MANUAL_VIOLATION',
            'detection_mode'    => ViolationType::DETECTION_MANUAL,
            'trigger_mode'      => ViolationType::TRIGGER_PER_INCIDENT,
            'threshold_minutes' => 0,
            'requires_approval' => false,
            'is_active'         => true,
        ]);
        ViolationEscalationRule::create([
            'violation_type_id' => $violationType->id,
            'step_order'        => 1,
            'action_type'       => ViolationEscalationRule::ACTION_SALARY_DEDUCTION,
            'deduction_type'    => ViolationEscalationRule::DEDUCTION_DAYS,
            'deduction_value'   => 1.5,
            'validity_months'   => 3,
        ]);

        $action = app(DisciplinaryEngineService::class)->recordViolation(
            employee: $employee,
            violationType: $violationType,
            violationDate: "{$this->year}-01-10",
            reason: 'اختبار'
        );

        // الخصم = 1.5 يوم × أجر اليوم 1,000 (نفس أجر اليوم المعتمد في مسير الرواتب)
        $this->assertEquals('approved', $action->status);
        $this->assertEquals(1500.00, (float) $action->deduction_amount);
        $this->assertStringStartsWith("DA-{$this->year}-", $action->number);

        $preview = $this->payrollService->previewPayslip($employee, $january, PayrollRunType::Regular);
        $this->assertEquals(1500.00, $this->lineAmount($preview, 'PENALTY'));
        $this->assertEquals(34250.00 - 1500.00, $preview['totals']['net_salary']);

        $batch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee]),
            $january,
            PayrollRunType::Regular,
            'مسير يناير'
        );

        $input = PayrollInput::where('disciplinary_action_id', $action->id)->firstOrFail();
        $this->assertTrue($input->is_processed);
        $this->assertEquals($batch->id, $input->payroll_batch_id);

        $entry = JournalEntry::with('details')->findOrFail($batch->journal_entry_id);
        $this->assertEquals(round((float) $entry->details->sum('debit'), 2), round((float) $entry->details->sum('credit'), 2));
        $penaltyCredit = (float) $entry->details->where('account_id', $this->penaltiesIncomeAccount->id)->sum('credit');
        $this->assertEquals(1500.00, round($penaltyCredit, 2));
    }

    #[Test]
    public function it_tags_income_statement_lines_with_the_inherited_department_cost_center_including_deductions(): void
    {
        $january = $this->createPayPeriod(1);

        $branch = CostCenter::create(['code' => 'KRT', 'name' => 'فرع الخرطوم', 'is_active' => true]);
        $administration = Department::create([
            'name' => 'إدارة الفرع', 'code' => 'D-ADM', 'type' => DepartmentType::Administration, 'cost_center_id' => $branch->id, 'is_active' => true,
        ]);
        // قسم فرعي بلا مركز تكلفة: يرث مركز إدارته
        $section = Department::create([
            'name' => 'قسم المبيعات', 'code' => 'D-SAL', 'type' => DepartmentType::Section, 'parent_id' => $administration->id, 'is_active' => true,
        ]);

        $employee = $this->createEmployeeOnStandardStructure('موظف القسم الفرعي');
        $employee->update(['department_id' => $section->id]);
        $this->createPenaltyInput($employee, 1000, "{$this->year}-01-15");

        $batch = $this->payrollPostingService->postPayrollBatch(
            collect([$employee->fresh()]),
            $january,
            PayrollRunType::Regular,
            'مسير يناير'
        );

        $details = JournalEntry::with('details.account')->findOrFail($batch->journal_entry_id)->details;

        foreach ($details as $detail) {
            $isProfitLoss = in_array($detail->account->type, [AccountType::REVENUE, AccountType::EXPENSE], true);
            $this->assertSame(
                $isProfitLoss ? $branch->id : null,
                $detail->cost_center_id !== null ? (int) $detail->cost_center_id : null,
                "سطر الحساب {$detail->account->code} يجب أن يحمل مركز التكلفة " . ($isProfitLoss ? 'الموروث' : 'فارغاً')
            );
        }

        // الجزاء (استقطاع على حساب إيراد) يحمل مركز تكلفة الموظف
        $penaltyLine = $details->firstWhere('account_id', $this->penaltiesIncomeAccount->id);
        $this->assertEquals(1000.00, round((float) $penaltyLine->credit, 2));
        $this->assertSame($branch->id, (int) $penaltyLine->cost_center_id);
    }

    #[Test]
    public function it_stops_payroll_naming_the_employee_when_a_required_cost_center_is_missing(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف بلا قسم');

        Account::where('code', '6101')->update(['requires_cost_center' => true]);

        try {
            $this->payrollPostingService->postPayrollBatch(collect([$employee]), $january, PayrollRunType::Regular, 'مسير يناير');
            $this->fail('كان يجب إيقاف الاعتماد لغياب مركز تكلفة الموظف.');
        } catch (Exception $e) {
            $this->assertStringContainsString('موظف بلا قسم', $e->getMessage());
            $this->assertStringContainsString('6101', $e->getMessage());
        }
    }

    #[Test]
    public function it_carries_over_an_input_dated_in_an_already_posted_period_into_the_next_open_period(): void
    {
        $january = $this->createPayPeriod(1);
        $february = $this->createPayPeriod(2);
        $employee = $this->createEmployeeOnStandardStructure('موظف الجزاء المتأخر');

        $this->payrollPostingService->postPayrollBatch(collect([$employee]), $january, PayrollRunType::Regular, 'مسير يناير');

        // جزاء بتاريخ يناير اعتُمد بعد ترحيل يناير
        $lateInput = $this->createPenaltyInput($employee, 800, "{$this->year}-01-20");

        $preview = $this->payrollService->previewPayslip($employee->fresh(), $february, PayrollRunType::Regular);
        $this->assertEquals(800.00, $this->lineAmount($preview, 'PENALTY'));

        $item = collect($preview['transparency']['input_items'])->firstWhere('id', $lateInput->id);
        $this->assertNotNull($item);
        $this->assertTrue($item['is_carried_over']);
        $this->assertEquals('PENALTY', $item['salary_rule_code']);

        $febBatch = $this->payrollPostingService->postPayrollBatch(collect([$employee->fresh()]), $february, PayrollRunType::Regular, 'مسير فبراير');

        $lateInput->refresh();
        $this->assertTrue($lateInput->is_processed);
        $this->assertEquals($febBatch->id, $lateInput->payroll_batch_id);
    }

    #[Test]
    public function it_stops_payroll_with_a_clear_message_when_an_amount_has_no_active_receiving_rule_and_never_marks_it_processed(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف بدون قاعدة جزاءات');

        SalaryRule::where('system_source', SalaryRuleSystemSource::Penalty->value)->update(['system_source' => null]);
        $input = $this->createPenaltyInput($employee, 600, "{$this->year}-01-12");

        try {
            $this->payrollService->previewPayslip($employee, $january, PayrollRunType::Regular);
            $this->fail('يجب إيقاف المعاينة عند وجود جزاء لا توجد قاعدة تستقبله.');
        } catch (Exception $e) {
            $this->assertStringContainsString(SalaryRuleSystemSource::Penalty->label(), $e->getMessage());
        }

        try {
            $this->payrollPostingService->postPayrollBatch(collect([$employee]), $january, PayrollRunType::Regular, 'مسير يناير');
            $this->fail('يجب إيقاف الترحيل عند وجود جزاء لا توجد قاعدة تستقبله.');
        } catch (Exception) {
            // متوقع
        }

        $input->refresh();
        $this->assertFalse($input->is_processed);
        $this->assertNull($input->payroll_batch_id);

        // معطلة بدلاً من غير مربوطة: نفس الحماية
        $penaltyRule = SalaryRule::where('code', 'PENALTY')->firstOrFail();
        $penaltyRule->update(['system_source' => SalaryRuleSystemSource::Penalty, 'is_active' => false]);

        $this->expectException(Exception::class);
        $this->payrollService->previewPayslip($employee->fresh(), $january, PayrollRunType::Regular);
    }

    #[Test]
    public function it_applies_only_the_routed_amount_for_a_rule_outside_the_structure_and_orders_it_before_deductions(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف بدل خاص');

        $specialRule = SalaryRule::create([
            'name'                => 'بدل مهمة خاصة',
            'code'                => 'SPECIAL_TASK',
            'category'            => SalaryRuleCategory::Allowance,
            'type'                => SalaryRuleType::Fixed,
            'value'               => 500,
            'account_mapping_key' => 'hr_other_allowances',
            'is_active'           => true,
        ]);

        PayrollInput::create([
            'employee_id'    => $employee->id,
            'salary_rule_id' => $specialRule->id,
            'type'           => 'allowance',
            'amount'         => 300,
            'date'           => "{$this->year}-01-15",
            'reason'         => 'مهمة خاصة',
            'is_processed'   => false,
            'created_by'     => $this->adminUser->id,
        ]);

        $preview = $this->payrollService->previewPayslip($employee, $january, PayrollRunType::Regular);

        // المبلغ الموجه فقط (300) وليس قيمة القاعدة الثابتة + المدخل (800)
        $this->assertEquals(300.00, $this->lineAmount($preview, 'SPECIAL_TASK'));
        $this->assertEquals(38300.00, $preview['totals']['total_allowances']);

        $codes = collect($preview['lines'])->pluck('code')->all();
        $this->assertLessThan(array_search('GOSI', $codes, true), array_search('SPECIAL_TASK', $codes, true));
    }

    #[Test]
    public function it_never_deducts_absence_before_an_approved_decision_and_shows_pending_cases_in_the_preview(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف غائب');

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date'        => "{$this->year}-01-05",
            'status'      => 'absent',
        ]);

        // لائحة غياب تتطلب اعتماداً (التحقيق): الدرجة الأولى إنذار كتابي مع خصم أجر يوم
        $absenceType = ViolationType::create([
            'name'              => 'الغياب بدون إذن',
            'code'              => 'TEST_UNEXCUSED_ABSENCE',
            'detection_mode'    => ViolationType::DETECTION_MANUAL,
            'trigger_mode'      => ViolationType::TRIGGER_PER_INCIDENT,
            'threshold_minutes' => 0,
            'requires_approval' => true,
            'is_active'         => true,
        ]);
        ViolationEscalationRule::create([
            'violation_type_id' => $absenceType->id,
            'step_order'        => 1,
            'action_type'       => ViolationEscalationRule::ACTION_WRITTEN_WARNING,
            'deduction_type'    => ViolationEscalationRule::DEDUCTION_DAYS,
            'deduction_value'   => 1,
            'validity_months'   => 6,
        ]);

        $engine = app(DisciplinaryEngineService::class);
        $action = $engine->recordViolation($employee, $absenceType, "{$this->year}-01-05", 'غياب يوم 5');
        $this->assertEquals('pending', $action->status);

        // 1. قبل القرار: لا خصم آلي للغياب ولا للجزاء، مع تنبيه بالحالة المعلقة وقيمتها المتوقعة
        $pendingPreview = $this->payrollService->previewPayslip($employee, $january, PayrollRunType::Regular);
        $this->assertEquals(34250.00, $pendingPreview['totals']['net_salary']);
        $this->assertNull($this->lineAmount($pendingPreview, 'PENALTY'));
        $this->assertNull($this->lineAmount($pendingPreview, 'ABSENCE'));
        $this->assertNull($this->lineAmount($pendingPreview, 'UNPAID_LEAVE'));

        $pending = $pendingPreview['transparency']['pending_disciplinary_actions'];
        $this->assertCount(1, $pending);
        $this->assertEquals($action->number, $pending[0]['number']);
        $this->assertEquals(1000.00, $pending[0]['expected_deduction_amount']);

        // 2. بعد اعتماد قرار التحقيق: يُخصم ما قرره فقط ويختفي التنبيه
        $engine->approveAction($action);

        $approvedPreview = $this->payrollService->previewPayslip($employee->fresh(), $january, PayrollRunType::Regular);
        $this->assertEquals(1000.00, $this->lineAmount($approvedPreview, 'PENALTY'));
        $this->assertEquals(34250.00 - 1000.00, $approvedPreview['totals']['net_salary']);
        $this->assertCount(0, $approvedPreview['transparency']['pending_disciplinary_actions']);
    }

    #[Test]
    public function it_keeps_formulas_on_system_variables_working_in_periods_without_values(): void
    {
        $january = $this->createPayPeriod(1);
        $employee = $this->createEmployeeOnStandardStructure('موظف منتظم');

        // معادلة الإجازات غير المدفوعة (UNPAID_LEAVE_DAYS * DAILY_WAGE) تُحسب صفراً دون أخطاء في فترة بلا إجازات
        $preview = $this->payrollService->previewPayslip($employee, $january, PayrollRunType::Regular);
        $this->assertNull($this->lineAmount($preview, 'UNPAID_LEAVE'));
        $this->assertEquals(0.0, (float) $preview['raw_inputs']['UNPAID_LEAVE_DAYS']);
        $this->assertEquals(1000.0, (float) $preview['raw_inputs']['DAILY_WAGE']);
        $this->assertEquals(34250.00, $preview['totals']['net_salary']);
    }

    #[Test]
    public function it_pays_a_leaver_his_worked_days_with_his_gratuity_and_remaining_loan_then_nothing(): void
    {
        $this->travelTo("{$this->year}-04-16 10:00:00");
        $april = $this->createPayPeriod(4);
        $may = $this->createPayPeriod(5);
        $employee = $this->createEmployeeOnStandardStructure('موظف مستقيل');

        $loan = Loan::create([
            'employee_id' => $employee->id, 'amount' => 2000, 'deduction_start_date' => "{$this->year}-04-01",
            'installments_count' => 2, 'status' => 'paid_to_employee',
        ]);
        foreach ([4, 5] as $month) {
            $loan->installments()->create(['amount' => 1000, 'due_month' => sprintf('%d-%02d-01', $this->year, $month), 'status' => 'pending']);
        }

        // آخر يوم عمل 15 أبريل: نصف الشهر
        $action = app(EmployeeActionService::class)->submit($employee, [
            'type' => 'termination', 'effective_date' => "{$this->year}-04-15", 'exit_reason' => 'resignation',
            'gratuity_amount' => 5000, 'deducts_loans' => true,
        ], $this->adminUser, true);
        $this->assertSame('executed', $action->status->value);

        $eligible = $this->payrollService->getEligibleEmployees($april, PayrollRunType::Regular);
        $this->assertTrue($eligible->contains('id', $employee->id));

        $preview = $this->payrollService->previewPayslip($employee->fresh(), $april, PayrollRunType::Regular);
        $this->assertEquals(15000.00, $this->lineAmount($preview, 'BASIC'));
        $this->assertEquals(5000.00, $this->lineAmount($preview, 'END_OF_SERVICE'));
        $this->assertEquals(2000.00, $this->lineAmount($preview, 'LOAN'));

        $this->assertFalse($this->payrollService->getEligibleEmployees($may, PayrollRunType::Regular)->contains('id', $employee->id));
    }

    #[Test]
    public function it_pays_each_period_with_its_own_salary_after_a_raise(): void
    {
        $this->travelTo("{$this->year}-04-10 10:00:00");
        $april = $this->createPayPeriod(4);
        $may = $this->createPayPeriod(5);
        $employee = $this->createEmployeeOnStandardStructure('موظف مترقٍ');

        app(EmployeeActionService::class)->submit($employee, [
            'type' => 'promotion', 'effective_date' => "{$this->year}-05-01", 'to_salary' => 40000,
        ], $this->adminUser, true);
        $this->travelTo("{$this->year}-05-01 01:00:00");
        $this->assertSame(['executed' => 1, 'blocked' => 0], app(EmployeeActionService::class)->executeDue());

        $basic = fn (PayPeriod $period): ?float => $this->lineAmount(
            $this->payrollService->previewPayslip($employee->fresh(), $period, PayrollRunType::Regular),
            'BASIC'
        );
        $this->assertEquals(30000.00, $basic($april));
        $this->assertEquals(40000.00, $basic($may));
    }

    #[Test]
    public function it_validates_system_source_binding_and_input_rule_compatibility_on_the_api(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
        Sanctum::actingAs($superAdmin);

        // مصدر مربوط مسبقاً بقاعدة أخرى
        $this->postJson('/api/hr/salary-rules', [
            'name'          => 'جزاءات مكررة',
            'code'          => 'PENALTY_TWO',
            'category'      => SalaryRuleCategory::Deduction->value,
            'type'          => SalaryRuleType::Input->value,
            'system_source' => SalaryRuleSystemSource::Penalty->value,
        ])->assertStatus(422)->assertJsonValidationErrors('system_source');

        // فئة غير متوافقة مع المصدر
        $this->postJson('/api/hr/salary-rules', [
            'name'          => 'سلف كاستحقاق',
            'code'          => 'LOAN_ALLOWANCE',
            'category'      => SalaryRuleCategory::Allowance->value,
            'type'          => SalaryRuleType::Input->value,
            'system_source' => SalaryRuleSystemSource::LoanInstallment->value,
        ])->assertStatus(422)->assertJsonValidationErrors('system_source');

        // كود محجوز لمتغير نظام
        $this->postJson('/api/hr/salary-rules', [
            'name'     => 'كود محجوز',
            'code'     => 'daily_wage',
            'category' => SalaryRuleCategory::Allowance->value,
            'type'     => SalaryRuleType::Fixed->value,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        // أرشفة قاعدة مربوطة بمصدر ممنوعة
        $penaltyRule = SalaryRule::where('code', 'PENALTY')->firstOrFail();
        $this->deleteJson("/api/hr/salary-rules/{$penaltyRule->id}")->assertStatus(422);

        // حافز موجه لقاعدة استقطاع
        $employee = $this->createEmployeeOnStandardStructure('موظف حركة غير متوافقة');
        $this->postJson('/api/hr/payroll-inputs', [
            'employee_id'    => $employee->id,
            'salary_rule_id' => $penaltyRule->id,
            'type'           => 'bonus',
            'amount'         => 100,
            'date'           => "{$this->year}-01-10",
            'reason'         => 'اختبار',
        ])->assertStatus(422)->assertJsonValidationErrors('salary_rule_id');
    }
}
