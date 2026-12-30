<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Models\User;
use App\Modules\HR\Database\Seeders\HRPermissionsSeeder;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Enums\PayrollRunType;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\PayrollBatch;
use App\Modules\HR\Models\Payslip;
use App\Modules\HR\Models\Shift;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use App\Modules\HR\Models\WorkingSchedule;
use App\Modules\HR\Models\WorkingScheduleLine;
use App\Modules\HR\Services\AttendanceService;
use App\Modules\HR\Services\EmployeeActionContextService;
use Laravel\Sanctum\Sanctum;
use Tests\ApiTestCase;

/**
 * دورة الإجازة من طلب الموظف إلى الرصيد والحضور والراتب
 */
class LeaveCycleTest extends ApiTestCase
{
    private const URL = '/api/hr/leave-requests';

    public function test_leave_from_request_to_balance_attendance_and_payroll(): void
    {
        $this->travelTo('2027-03-10');
        $this->seed(HRPermissionsSeeder::class);

        $department = Department::create(['name' => 'المبيعات', 'code' => 'SALES-L']);
        $worker = $this->userWith('hr.leaves.request', 'hr.loans.request');
        $hr = $this->userWith('hr.leaves.manage', 'hr.leaves.approve');
        $employee = $this->employee('عامل', $department, $worker);
        $officer = $this->employee('موظف موارد', $department, $hr);
        $period = $this->contractWithDailyShift($employee);
        $penaltyType = $this->absencePenalty();

        // الأنواع: براتب له رصيد، وبدون راتب لا رصيد له
        Sanctum::actingAs($hr);
        $annual = $this->postJson('/api/hr/leave-types', ['name' => 'سنوية', 'is_paid' => true, 'max_days_per_year' => 20])->assertCreated()->json('data.id');
        $unpaid = $this->postJson('/api/hr/leave-types', ['name' => 'بدون راتب', 'is_paid' => false])->assertCreated()->json('data.id');

        // حساب بلا موظف لا يطلب ولا يرى
        Sanctum::actingAs($this->userWith('hr.leaves.request'));
        $this->postJson(self::URL, $this->leave($annual, '2027-04-01', '2027-04-02'))->assertJsonValidationErrors('employee_id');

        // إجازة بين سنتين: كل سنة من رصيدها، والموظف لا يعتمد
        Sanctum::actingAs($worker);
        $newYear = $this->postJson(self::URL, $this->leave($annual, '2027-12-30', '2028-01-02'))->assertCreated()->json('data');
        $this->assertSame([$employee->id, 'pending', 4], [$newYear['employee_id'], $newYear['status'], (int) $newYear['total_days']]);
        $this->postJson(self::URL, $this->leave($annual, '2028-01-01', '2028-01-05'))->assertJsonValidationErrors('leave');
        $this->postJson(self::URL, $this->leave($annual, '2027-06-01', '2027-06-19'))->assertJsonValidationErrors('leave');
        $this->postJson(self::URL . "/{$newYear['id']}/approve")->assertForbidden();

        Sanctum::actingAs($hr);
        $this->postJson(self::URL . "/{$newYear['id']}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertRemaining($employee, $annual, 2027, 18);
        $this->assertRemaining($employee, $annual, 2028, 18);
        $this->putJson(self::URL . "/{$newYear['id']}", ['reason' => 'تعديل'])->assertForbidden();

        // مرضية بعد غياب مسجل: يصير إجازة ويلغى جزاؤه، ويوم الحضور لا يُمس
        $attendance = app(AttendanceService::class);
        foreach (['2027-03-01', '2027-03-02'] as $date) {
            $attendance->processDailyAttendance($employee, $date, null, null);
        }
        $attendance->processDailyAttendance($employee, '2027-03-03', '08:00', '16:00');
        $penalty = EmployeeDisciplinaryAction::where('violation_type_id', $penaltyType->id)->sole();

        $sick = $this->postJson(self::URL, $this->leave($annual, '2027-03-01', '2027-03-03') + ['employee_id' => $employee->id])->assertCreated()->json('data.id');
        $this->getJson(self::URL . "/{$sick}/review")->assertOk()
            ->assertJsonPath('data.absences', ['2027-03-01', '2027-03-02'])
            ->assertJsonPath('data.attended', ['2027-03-03'])
            ->assertJsonPath('data.balances.0.after', 15)
            ->assertJsonPath('data.problems', []);
        $this->postJson(self::URL . "/{$sick}/approve")->assertOk();
        $this->assertDays($employee, ['on_leave', 'on_leave', 'present']);
        $this->assertSame(EmployeeDisciplinaryAction::STATUS_CANCELLED, $penalty->fresh()->status);

        // عودة مبكرة: يعود الباقي، واليوم الذي لم يحضره يعود غياباً
        $this->postJson(self::URL . "/{$sick}/return", ['last_day' => '2027-03-03'])->assertJsonValidationErrors('last_day');
        $this->postJson(self::URL . "/{$sick}/return", ['last_day' => '2027-03-01'])->assertOk()->assertJsonPath('data.total_days', 1);
        $this->assertDays($employee, ['on_leave', 'absent', 'present']);
        $this->assertRemaining($employee, $annual, 2027, 17);

        // راتب مُرحّل: تنبيه ثم تأكيد. بدون راتب لا يمس الرصيد
        $this->postedPayslip($employee, $period);
        $unpaidLeave = $this->postJson(self::URL, $this->leave($unpaid, '2027-03-20', '2027-03-21') + ['employee_id' => $employee->id])->assertCreated()->json('data.id');
        $this->postJson(self::URL . "/{$unpaidLeave}/approve")->assertJsonValidationErrors('confirm_payroll');
        $this->postJson(self::URL . "/{$unpaidLeave}/approve", ['confirm_payroll' => true])->assertOk();
        $this->postJson(self::URL . "/{$unpaidLeave}/cancel", ['reason' => 'لم يسافر', 'confirm_payroll' => true])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertRemaining($employee, $annual, 2027, 17);

        // لا يعتمد أحد طلبه، والرفض بسبب يراه الموظف
        $own = $this->postJson(self::URL, $this->leave($annual, '2027-05-01', '2027-05-02'))->assertCreated()->json('data');
        $this->assertSame($officer->id, $own['employee_id']);
        $this->postJson(self::URL . "/{$own['id']}/approve")->assertJsonValidationErrors('leave');

        $refused = $this->postJson(self::URL, $this->leave($annual, '2027-07-01', '2027-07-02') + ['employee_id' => $employee->id])->json('data.id');
        $this->postJson(self::URL . "/{$refused}/reject")->assertJsonValidationErrors('reason');
        $this->postJson(self::URL . "/{$refused}/reject", ['reason' => 'موسم'])->assertOk();

        // تعديل الرصيد، ثم أيام النوع لمن لم يُعدّل رصيده
        $this->putJson('/api/hr/leave-balances', ['employee_id' => $employee->id, 'leave_type_id' => $annual, 'year' => 2027, 'remaining' => 9])->assertOk();
        $this->putJson("/api/hr/leave-types/{$annual}", ['name' => 'سنوية', 'is_paid' => true, 'max_days_per_year' => 25])->assertOk();
        $this->assertRemaining($employee, $annual, 2027, 9);
        $this->assertRemaining($employee, $annual, 2028, 23);
        $this->deleteJson("/api/hr/leave-types/{$annual}")->assertUnprocessable();
        $this->assertEquals([['name' => 'سنوية', 'days' => 25]], app(EmployeeActionContextService::class)->for($officer, $hr)['dues']['leaves']->all());

        // «طلباتي»: ما يخص الموظف وحده، وسلفته باسمه
        Sanctum::actingAs($worker);
        $loan = $this->postJson('/api/hr/loans', ['amount' => 100, 'reason' => 'علاج', 'deduction_start_date' => '2027-04-01', 'installments_count' => 1])->assertCreated()->json('data');
        $this->assertSame([$employee->id, 'pending'], [$loan['employee_id'], $loan['status']]);
        $mine = $this->getJson('/api/hr/my-requests')->assertOk()->json('data');
        $this->assertCount(4, $mine['leaves']);
        $this->assertSame('موسم', $mine['leaves'][0]['decision_note']);
        $this->assertCount(1, $mine['loans']);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 4);
        $this->getJson(self::URL . "/{$own['id']}")->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function leave(int $type, string $from, string $to): array
    {
        return ['leave_type_id' => $type, 'start_date' => $from, 'end_date' => $to];
    }

    private function assertRemaining(Employee $employee, int $type, int $year, float $expected): void
    {
        $user = auth()->user();
        $balances = $this->getJson("/api/hr/leave-balances?year={$year}&employee_id={$employee->id}")->assertOk()->json('data.0.balances');
        $this->assertEquals($expected, collect($balances)->firstWhere('leave_type_id', $type)['remaining'], "رصيد {$year}");
        Sanctum::actingAs($user);
    }

    /** @param  array<int, string>  $expected حالات 1 و2 و3 مارس */
    private function assertDays(Employee $employee, array $expected): void
    {
        $this->assertSame($expected, AttendanceLog::where('employee_id', $employee->id)->orderBy('date')->pluck('status')->all());
    }

    private function userWith(string ...$permissions): User
    {
        return tap(User::factory()->create())->givePermissionTo($permissions)->fresh();
    }

    private function employee(string $name, Department $department, User $user): Employee
    {
        return Employee::create([
            'full_name'       => $name,
            'employee_number' => "EMP-L{$user->id}",
            'join_date'       => '2025-01-01',
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method'  => PaymentMethod::Bank,
            'department_id'   => $department->id,
            'user_id'         => $user->id,
        ]);
    }

    private function contractWithDailyShift(Employee $employee): PayPeriod
    {
        $payGroup = PayGroup::create(['name' => 'شهري', 'frequency' => SalaryFrequency::Monthly]);
        $shift = Shift::create(['name' => 'صباحية', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_period_minutes' => 15, 'is_active' => true]);
        $schedule = WorkingSchedule::create(['name' => 'يومي', 'type' => 'fixed', 'cycle_days' => 1]);
        WorkingScheduleLine::create(['working_schedule_id' => $schedule->id, 'day_number' => 1, 'shift_id' => $shift->id]);

        Contract::create([
            'employee_id'         => $employee->id,
            'pay_group_id'        => $payGroup->id,
            'working_schedule_id' => $schedule->id,
            'schedule_start_date' => '2027-01-01',
            'basic_salary'        => 1000,
            'start_date'          => '2027-01-01',
            'is_active'           => true,
        ]);

        return PayPeriod::create(['pay_group_id' => $payGroup->id, 'name' => 'مارس 2027', 'start_date' => '2027-03-01', 'end_date' => '2027-03-31', 'status' => 'open']);
    }

    /** غيابان في الفترة يصدران جزاءً تلقائياً */
    private function absencePenalty(): ViolationType
    {
        $type = ViolationType::create([
            'name'              => 'غياب متكرر',
            'code'              => 'ABSENT-L',
            'detection_mode'    => ViolationType::DETECTION_ATTENDANCE_ABSENT,
            'trigger_mode'      => ViolationType::TRIGGER_CUMULATIVE_MONTHLY,
            'threshold_minutes' => 2,
            'requires_approval' => true,
            'is_active'         => true,
        ]);
        ViolationEscalationRule::create([
            'violation_type_id' => $type->id,
            'step_order'        => 1,
            'action_type'       => ViolationEscalationRule::ACTION_WRITTEN_WARNING,
            'validity_months'   => 6,
        ]);

        return $type;
    }

    private function postedPayslip(Employee $employee, PayPeriod $period): void
    {
        $batch = PayrollBatch::create(['number' => 'PB-L1', 'name' => 'مارس', 'pay_period_id' => $period->id, 'run_type' => PayrollRunType::Regular, 'status' => 'posted']);
        Payslip::create([
            'payroll_batch_id' => $batch->id,
            'employee_id'      => $employee->id,
            'basic_salary'     => 1000,
            'total_allowances' => 0,
            'total_deductions' => 0,
            'net_salary'       => 1000,
            'details'          => [],
        ]);
    }
}
