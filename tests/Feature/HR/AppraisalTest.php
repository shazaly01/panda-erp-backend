<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Models\User;
use App\Modules\HR\Database\Seeders\HRPermissionsSeeder;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Models\AppraisalPolicy;
use App\Modules\HR\Models\AttendanceLog;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\DailyRating;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\LeaveType;
use App\Modules\HR\Models\Shift;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use App\Modules\HR\Models\WorkingSchedule;
use App\Modules\HR\Models\WorkingScheduleLine;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\ApiTestCase;

/**
 * تقييم الأداء: كل حالات الشركات (ببصمة ودونها، بمشرفين ودونهم) على شهر سبتمبر 2026، واليوم 5 أكتوبر 2026
 */
class AppraisalTest extends ApiTestCase
{
    private const URL = '/api/hr/appraisals';
    private const MONTH = '2026-09';

    private int $sequence = 1;
    private ?WorkingSchedule $schedule = null;

    private Department $company;
    private Department $sales;
    private Employee $director;
    private Employee $supervisor;
    private Employee $worker;
    private User $directorUser;
    private User $supervisorUser;
    private User $hrUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
        $this->seed(HRPermissionsSeeder::class);

        // الإدارة العامة وعليها المدير، وتحتها قسم المبيعات وعليه المشرف
        $this->company = Department::create(['name' => 'الإدارة العامة']);
        $this->sales = Department::create(['name' => 'المبيعات', 'parent_id' => $this->company->id]);

        $this->directorUser = $this->userWith('hr.appraisals.rate');
        $this->supervisorUser = $this->userWith('hr.appraisals.rate');
        $this->hrUser = $this->userWith('hr.appraisals.manage');

        $this->director = $this->employee('المدير', $this->company, ['user_id' => $this->directorUser->id]);
        $this->supervisor = $this->employee('المشرف', $this->sales, ['user_id' => $this->supervisorUser->id]);
        $this->worker = $this->employee('الموظف', $this->sales);

        $this->company->supervisors()->attach($this->director);
        $this->sales->supervisors()->attach($this->supervisor);
    }

    // --- الإعداد ---

    public function test_nothing_works_until_the_policy_is_saved_once(): void
    {
        Sanctum::actingAs($this->hrUser);

        $this->getJson(self::URL . '/team')->assertOk()
            ->assertJsonPath('data.policy.is_configured', false)
            ->assertJsonPath('data.tabs', [])
            ->assertJsonPath('data.policy.supervisor_weight', 40)
            ->assertJsonPath('data.policy.manager_points', ['جودة العمل', 'الالتزام والتعاون'])
            ->assertJsonCount(5, 'data.grades');
        $this->getJson(self::URL . '/team/day')->assertUnprocessable()->assertJsonValidationErrors('policy');

        $this->putJson(self::URL . '/policy', $this->policyData())->assertCreated();
        $this->putJson(self::URL . '/policy', $this->policyData())->assertOk();

        $this->getJson(self::URL . '/team')->assertOk()
            ->assertJsonPath('data.policy.is_configured', true)
            ->assertJsonPath('data.tabs', ['day', 'month']);
        $this->assertSame(1, AppraisalPolicy::count());
    }

    public function test_policy_weights_must_total_one_hundred_and_the_system_part_needs_a_source(): void
    {
        Sanctum::actingAs($this->hrUser);

        $this->putJson(self::URL . '/policy', $this->policyData(['manager_weight' => 30]))
            ->assertUnprocessable()->assertJsonValidationErrors('weights');
        $this->putJson(self::URL . '/policy', $this->policyData(['uses_attendance' => false, 'uses_penalties' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('system_weight');

        $this->assertSame(0, AppraisalPolicy::count());
    }

    // --- الدرجة ---

    public function test_total_is_supervisor_plus_system_plus_manager(): void
    {
        $this->policy();
        $this->attend($this->worker, late: ['2026-09-02', '2026-09-03', '2026-09-06', '2026-09-07'], absent: ['2026-09-10']);
        $this->rateDays($this->worker, 'very_good', ['2026-09-01', '2026-09-02']);

        // المدير لم يقيّم بعد: غير مكتمل لا صفر
        $before = $this->resultOf($this->worker);
        $this->assertSame('incomplete', $before['status']);
        $this->assertNull($before['total']);
        $this->assertSame(['manager'], $before['missing']);
        $this->assertSame(['المدير'], $before['parts']['manager']['evaluators']);

        Sanctum::actingAs($this->directorUser);
        $this->postJson(self::URL . '/team/month', ['month' => self::MONTH, 'ratings' => [
            ['employee_id' => $this->worker->id, 'manager_grades' => ['excellent', 'fair']],
        ]])->assertOk();

        $result = $this->resultOf($this->worker);
        $this->assertSame('complete', $result['status']);
        $this->assertEquals(36, $result['parts']['supervisor']['score']);
        $this->assertSame(2, $result['parts']['supervisor']['rated_days']);
        $this->assertSame(29, $result['parts']['supervisor']['attended_days']);
        $this->assertEquals(32, $result['parts']['system']['score']);
        $this->assertCount(5, $result['parts']['system']['lines']);
        $this->assertEquals(16, $result['parts']['manager']['score']);
        $this->assertSame('جودة العمل', $result['parts']['manager']['points'][0]['point']);
        $this->assertEquals(84, $result['total']);
        $this->assertSame('جيد جداً', $result['grade_label']);
    }

    public function test_a_working_day_without_a_log_is_absence_but_leave_is_not(): void
    {
        $this->policy();
        $this->attend($this->worker, skip: ['2026-09-10', '2026-09-20', '2026-09-21']);
        $this->leave($this->worker, '2026-09-20', '2026-09-21');

        $system = $this->resultOf($this->worker)['parts']['system'];

        $this->assertSame(1, $system['absent_days']);
        $this->assertSame('2026-09-10', $system['lines'][0]['date']);
        $this->assertEquals(36, $system['score']);
    }

    public function test_penalties_are_not_deducted_twice_and_only_approved_ones_count(): void
    {
        $this->policy();
        $this->attend($this->worker, late: ['2026-09-02']);

        $this->penalty($this->worker, '2026-09-02', ViolationType::DETECTION_ATTENDANCE_LATE, ViolationEscalationRule::ACTION_SALARY_DEDUCTION);
        $this->penalty($this->worker, '2026-09-04', ViolationType::DETECTION_ATTENDANCE_EARLY_LEAVE, ViolationEscalationRule::ACTION_WRITTEN_WARNING);
        $this->penalty($this->worker, '2026-09-05', ViolationType::DETECTION_MANUAL, ViolationEscalationRule::ACTION_SALARY_DEDUCTION);
        $this->penalty($this->worker, '2026-09-06', ViolationType::DETECTION_MANUAL, ViolationEscalationRule::ACTION_SUSPENSION, EmployeeDisciplinaryAction::STATUS_PENDING);

        $system = $this->resultOf($this->worker)['parts']['system'];

        // تأخير 1 + إنذار الانصراف المبكر 2 + خصم مالي 6
        $this->assertSame(['2026-09-02', '2026-09-04', '2026-09-05'], array_column($system['lines'], 'date'));
        $this->assertEquals(31, $system['score']);
    }

    public function test_employee_on_leave_all_month_is_not_rated(): void
    {
        $this->policy();
        $this->contract($this->worker);
        $this->leave($this->worker, '2026-09-01', '2026-09-30');

        $this->assertSame('not_applicable', $this->resultOf($this->worker)['status']);

        Sanctum::actingAs($this->supervisorUser);
        $ids = array_column(array_column($this->getJson(self::URL . '/team/month?month=' . self::MONTH)->json('data.items'), 'employee'), 'id');
        $this->assertNotContains($this->worker->id, $ids);
    }

    public function test_employee_without_any_attendance_record_is_scored_from_the_other_parts(): void
    {
        $this->policy();
        $this->rateDays($this->worker, 'excellent', ['2026-09-01']);
        $this->rateMonth($this->directorUser, $this->worker, ['manager_grades' => ['good', 'good']]);

        $result = $this->resultOf($this->worker);

        $this->assertFalse($result['parts']['system']['applies']);
        $this->assertNotNull($result['parts']['system']['reason']);
        // (40 + 15) من 60
        $this->assertEquals(91.7, $result['total']);
    }

    // --- أنواع الشركات ---

    public function test_company_without_attendance_uses_penalties_only(): void
    {
        $this->policy(['uses_attendance' => false]);
        $this->penalty($this->worker, '2026-09-02', ViolationType::DETECTION_ATTENDANCE_LATE, ViolationEscalationRule::ACTION_VERBAL_WARNING);

        $system = $this->resultOf($this->worker)['parts']['system'];
        $this->assertTrue($system['applies']);
        $this->assertEquals(38, $system['score']);

        // لا بصمة، فلا يُعرض أحد كغائب
        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team/day?date=2026-10-05')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_away', false);
    }

    public function test_company_without_supervisors_gives_the_manager_part_to_the_department_supervisor(): void
    {
        $this->policy(['supervisor_weight' => 0, 'system_weight' => 50, 'manager_weight' => 50]);
        $this->attend($this->worker);

        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team')->assertJsonPath('data.tabs', ['month']);
        $this->rateMonth($this->supervisorUser, $this->worker, ['manager_grades' => ['excellent', 'excellent']]);

        $result = $this->resultOf($this->worker);
        $this->assertFalse($result['parts']['supervisor']['applies']);
        $this->assertEquals(100, $result['total']);
    }

    public function test_supervisor_can_rate_once_a_month_instead_of_daily(): void
    {
        $this->policy(['supervisor_frequency' => 'monthly']);
        $this->attend($this->worker);

        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team')->assertJsonPath('data.tabs', ['month']);
        $this->getJson(self::URL . '/team/day')->assertUnprocessable();

        $items = $this->getJson(self::URL . '/team/month?month=' . self::MONTH)->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame(['supervisor' => true, 'manager' => false], $items[0]['can_rate']);

        $this->rateMonth($this->supervisorUser, $this->worker, ['supervisor_grade' => 'good']);
        $this->assertEquals(30, $this->resultOf($this->worker)['parts']['supervisor']['score']);
    }

    public function test_department_head_is_rated_by_the_department_above_and_the_top_one_by_hr(): void
    {
        $this->policy();

        $head = $this->resultOf($this->supervisor);
        $this->assertSame(['المدير'], $head['parts']['supervisor']['evaluators']);
        $this->assertSame([], $head['parts']['manager']['evaluators']);

        $top = $this->resultOf($this->director);
        $this->assertFalse($top['parts']['supervisor']['applies']);
        $this->assertSame('لا يوجد مشرف فوقه', $top['parts']['supervisor']['reason']);

        // من لا مدير له يظهر للموارد البشرية دون اختيار قسم
        Sanctum::actingAs($this->hrUser);
        $names = array_column(array_column($this->getJson(self::URL . '/team/month?month=' . self::MONTH)->json('data.items'), 'employee'), 'full_name');
        $this->assertEqualsCanonicalizing(['المدير', 'المشرف'], $names);
    }

    public function test_manager_written_in_the_employee_file_comes_first(): void
    {
        $this->policy();
        $other = $this->employee('مدير آخر', $this->company);
        $this->worker->update(['manager_id' => $other->id]);

        $this->assertSame(['مدير آخر'], $this->resultOf($this->worker)['parts']['manager']['evaluators']);
    }

    // --- التقييم اليومي ---

    public function test_supervisor_sees_present_team_first_and_saves_once(): void
    {
        $this->policy();
        $absent = $this->employee('الغائب', $this->sales);
        $this->contract($absent);
        $this->log($this->worker, '2026-10-05', 'late');

        Sanctum::actingAs($this->supervisorUser);
        $day = $this->getJson(self::URL . '/team/day?date=2026-10-05')->assertOk()
            ->assertJsonPath('data.is_editable', true)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.employee.id', $this->worker->id)
            ->assertJsonPath('data.items.0.presence', 'متأخر')
            ->assertJsonPath('data.items.1.is_away', true);
        $this->assertNotContains($this->supervisor->id, array_column(array_column($day->json('data.items'), 'employee'), 'id'));

        foreach (['good', 'excellent'] as $grade) {
            $this->postJson(self::URL . '/team/day', ['date' => '2026-10-05', 'ratings' => [
                ['employee_id' => $this->worker->id, 'grade' => $grade],
            ]])->assertOk();
        }

        $this->assertSame(1, DailyRating::count());
        $this->getJson(self::URL . '/team/day?date=2026-10-05')
            ->assertJsonPath('data.items.0.grade', 'excellent')
            ->assertJsonPath('data.items.0.rated_by', $this->supervisorUser->full_name);
    }

    public function test_nobody_is_shown_absent_before_the_day_logs_arrive(): void
    {
        $this->policy();

        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team/day')->assertOk()
            ->assertJsonPath('data.items.0.is_away', false)
            ->assertJsonPath('data.items.0.presence', 'لم يبصم');
    }

    public function test_weak_grade_needs_a_reason(): void
    {
        $this->policy();
        $weak = ['employee_id' => $this->worker->id, 'grade' => 'weak'];

        Sanctum::actingAs($this->supervisorUser);
        $this->postJson(self::URL . '/team/day', ['date' => '2026-10-05', 'ratings' => [$weak]])
            ->assertUnprocessable()->assertJsonValidationErrors('ratings.0.note');
        $this->postJson(self::URL . '/team/day', ['date' => '2026-10-05', 'ratings' => [$weak + ['note' => 'ترك موقعه']]])->assertOk();

        Sanctum::actingAs($this->directorUser);
        $this->postJson(self::URL . '/team/month', ['month' => self::MONTH, 'ratings' => [
            ['employee_id' => $this->worker->id, 'manager_grades' => ['weak', 'good']],
        ]])->assertUnprocessable()->assertJsonValidationErrors('ratings.0.manager_note');
        $this->postJson(self::URL . '/team/month', ['month' => self::MONTH, 'ratings' => [
            ['employee_id' => $this->worker->id, 'manager_grades' => ['good']],
        ]])->assertUnprocessable()->assertJsonValidationErrors('ratings.0.manager_grades');
    }

    public function test_missed_days_are_listed_and_can_be_completed_within_a_week_only(): void
    {
        $this->policy();
        $this->log($this->worker, '2026-10-01');
        $this->log($this->worker, '2026-10-04');
        $this->rateDays($this->worker, 'good', ['2026-10-01']);

        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team/day')->assertOk()->assertJsonPath('data.pending_days', ['2026-10-04']);

        $save = fn (string $date) => $this->postJson(self::URL . '/team/day', ['date' => $date, 'ratings' => [
            ['employee_id' => $this->worker->id, 'grade' => 'good'],
        ]]);
        $save('2026-09-28')->assertOk();
        $save('2026-09-27')->assertUnprocessable()->assertJsonValidationErrors('date');
        $save('2026-10-06')->assertUnprocessable()->assertJsonValidationErrors('date');

        // الموارد البشرية بلا مهلة، ويُسجَّل من أدخل
        Sanctum::actingAs($this->hrUser);
        $save('2026-09-15')->assertOk();
        $this->assertSame($this->hrUser->id, (int) DailyRating::whereDate('date', '2026-09-15')->value('rated_by'));
    }

    public function test_nobody_rates_himself_or_another_team(): void
    {
        $this->policy();
        $stranger = $this->employee('موظف قسم آخر', $this->company);

        Sanctum::actingAs($this->supervisorUser);
        foreach ([$this->supervisor, $stranger] as $employee) {
            $this->postJson(self::URL . '/team/day', ['date' => '2026-10-05', 'ratings' => [
                ['employee_id' => $employee->id, 'grade' => 'excellent'],
            ]])->assertUnprocessable()->assertJsonValidationErrors('ratings');
        }
        $this->postJson(self::URL . '/team/month', ['month' => self::MONTH, 'ratings' => [
            ['employee_id' => $this->worker->id, 'manager_grades' => ['excellent', 'excellent']],
        ]])->assertUnprocessable()->assertJsonValidationErrors('ratings');

        $this->assertSame(0, DailyRating::count());
    }

    // --- الإقفال ---

    public function test_closing_freezes_complete_results_and_leaves_the_rest_open(): void
    {
        $this->policy();
        $this->complete($this->worker);

        Sanctum::actingAs($this->hrUser);
        $this->postJson(self::URL . '/close', ['month' => '2026-10'])->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->postJson(self::URL . '/close', ['month' => self::MONTH])->assertOk()
            ->assertJsonPath('data.closed', 1)
            ->assertJsonPath('data.remaining', 2);

        // تغيير الإعداد أو الحضور لا يغيّر المقفل
        $total = $this->resultOf($this->worker)['total'];
        AppraisalPolicy::current()->update(['supervisor_weight' => 10, 'system_weight' => 10, 'manager_weight' => 80]);
        AttendanceLog::query()->delete();
        $closed = $this->resultOf($this->worker);
        $this->assertSame('closed', $closed['status']);
        $this->assertSame($total, $closed['total']);

        $this->postJson(self::URL . '/team/day', ['date' => '2026-09-15', 'ratings' => [
            ['employee_id' => $this->worker->id, 'grade' => 'good'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('ratings');

        $this->getJson(self::URL . "/employees/{$this->worker->id}/history")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.month', self::MONTH);
    }

    public function test_reopening_needs_a_reason_and_allows_correction(): void
    {
        $this->policy();
        $this->complete($this->worker);

        Sanctum::actingAs($this->hrUser);
        $this->postJson(self::URL . '/close', ['month' => self::MONTH])->assertOk();
        $url = self::URL . "/employees/{$this->worker->id}/reopen";

        $this->postJson($url, ['month' => self::MONTH])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($url, ['month' => self::MONTH, 'reason' => 'خطأ في الإدخال'])->assertOk();
        $this->postJson($url, ['month' => self::MONTH, 'reason' => 'مرة ثانية'])->assertUnprocessable()->assertJsonValidationErrors('month');

        // التقييمات باقية، ويمكن تصحيحها
        $this->assertSame('complete', $this->resultOf($this->worker)['status']);
        $this->rateMonth($this->directorUser, $this->worker, ['manager_grades' => ['good', 'good']]);
        $this->assertEquals(15, $this->resultOf($this->worker)['parts']['manager']['score']);
        $this->assertDatabaseHas('hr_monthly_appraisals', ['employee_id' => $this->worker->id, 'reopen_reason' => 'خطأ في الإدخال', 'closed_at' => null]);
    }

    // --- النتائج والصلاحيات ---

    public function test_results_list_filters_by_department_and_its_children(): void
    {
        $this->policy();
        Sanctum::actingAs($this->hrUser);

        $this->getJson(self::URL . '?month=' . self::MONTH)->assertOk()
            ->assertJsonPath('data.can_close', true)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonMissingPath('data.items.0.parts.system.lines');
        $this->getJson(self::URL . '?month=' . self::MONTH . "&department_id={$this->sales->id}")->assertJsonCount(2, 'data.items');
        $this->getJson(self::URL . '?month=' . self::MONTH . "&department_id={$this->company->id}")->assertJsonCount(3, 'data.items');
    }

    public function test_each_permission_opens_its_own_screen_only(): void
    {
        $this->policy();

        Sanctum::actingAs($this->supervisorUser);
        $this->getJson(self::URL . '/team/day')->assertOk();
        $this->getJson(self::URL . "/team/day?department_id={$this->sales->id}")->assertForbidden();
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL . '/policy')->assertForbidden();
        $this->postJson(self::URL . '/close', ['month' => self::MONTH])->assertForbidden();

        Sanctum::actingAs($this->userWith('hr.appraisals.view'));
        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL . '/team')->assertForbidden();
        $this->postJson(self::URL . '/close', ['month' => self::MONTH])->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson(self::URL . '/team')->assertForbidden();
        $this->getJson(self::URL . "/employees/{$this->worker->id}")->assertForbidden();
    }

    // --- أدوات ---

    private function policyData(array $overrides = []): array
    {
        return $overrides + [
            'supervisor_weight'    => 40,
            'system_weight'        => 40,
            'manager_weight'       => 20,
            'supervisor_frequency' => 'daily',
            'manager_points'       => ['جودة العمل', 'الالتزام والتعاون'],
            'uses_attendance'      => true,
            'uses_penalties'       => true,
            'late_deduction'       => 1,
            'absence_deduction'    => 4,
            'warning_deduction'    => 2,
            'penalty_deduction'    => 6,
        ];
    }

    private function policy(array $overrides = []): void
    {
        $policy = new AppraisalPolicy($this->policyData($overrides));
        $policy->created_at = '2026-09-01 08:00:00';
        $policy->save();
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findByName($permission, 'api'));

        return $user->fresh();
    }

    private function employee(string $name, Department $department, array $attributes = []): Employee
    {
        return Employee::create($attributes + [
            'full_name'       => $name,
            'employee_number' => sprintf('EMP-A%04d', $this->sequence++),
            'join_date'       => '2025-01-01',
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method'  => PaymentMethod::Bank,
            'department_id'   => $department->id,
        ]);
    }

    /**
     * عقد بدوام كل يوم، حتى تكون أيام الشهر كلها أيام عمل
     */
    private function contract(Employee $employee): void
    {
        if ($this->schedule === null) {
            $shift = Shift::create(['name' => 'صباحية', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_period_minutes' => 15, 'is_active' => true]);
            $this->schedule = WorkingSchedule::create(['name' => 'يومي', 'type' => 'fixed', 'cycle_days' => 1]);
            WorkingScheduleLine::create(['working_schedule_id' => $this->schedule->id, 'day_number' => 1, 'shift_id' => $shift->id]);
        }

        Contract::create([
            'employee_id'         => $employee->id,
            'working_schedule_id' => $this->schedule->id,
            'basic_salary'        => 1000,
            'start_date'          => '2026-01-01',
            'is_active'           => true,
        ]);
    }

    /**
     * حضور سبتمبر كاملاً، عدا أيام التأخير والغياب المسجل والأيام التي بلا سجل
     */
    private function attend(Employee $employee, array $late = [], array $absent = [], array $skip = []): void
    {
        $this->contract($employee);

        for ($day = 1; $day <= 30; $day++) {
            $date = sprintf('2026-09-%02d', $day);
            if (! in_array($date, $skip, true)) {
                $this->log($employee, $date, match (true) {
                    in_array($date, $late, true) => 'late',
                    in_array($date, $absent, true) => 'absent',
                    default => 'present',
                });
            }
        }
    }

    private function log(Employee $employee, string $date, string $status = 'present'): void
    {
        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date'        => $date,
            'status'      => $status,
            'check_in'    => $status === 'absent' ? null : '08:30',
        ]);
    }

    private function leave(Employee $employee, string $from, string $to): void
    {
        $type = LeaveType::create(['name' => 'سنوية', 'code' => 'ANNUAL-T']);
        LeaveRequest::create([
            'employee_id'   => $employee->id,
            'leave_type_id' => $type->id,
            'start_date'    => $from,
            'end_date'      => $to,
            'total_days'    => Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1,
            'status'        => 'approved',
        ]);
    }

    private function penalty(Employee $employee, string $date, string $detection, string $action, string $status = EmployeeDisciplinaryAction::STATUS_APPROVED): void
    {
        $number = $this->sequence++;
        $type = ViolationType::create(['name' => "مخالفة {$number}", 'code' => "V-{$number}", 'detection_mode' => $detection]);
        EmployeeDisciplinaryAction::create([
            'number'            => "DA-{$number}",
            'employee_id'       => $employee->id,
            'violation_type_id' => $type->id,
            'step_order'        => 1,
            'action_type'       => $action,
            'violation_date'    => $date,
            'status'            => $status,
        ]);
    }

    private function rateDays(Employee $employee, string $grade, array $dates): void
    {
        foreach ($dates as $date) {
            DailyRating::create(['employee_id' => $employee->id, 'date' => $date, 'grade' => $grade, 'rated_by' => $this->supervisorUser->id]);
        }
    }

    private function rateMonth(User $user, Employee $employee, array $rating): void
    {
        Sanctum::actingAs($user);
        $this->postJson(self::URL . '/team/month', ['month' => self::MONTH, 'ratings' => [['employee_id' => $employee->id] + $rating]])->assertOk();
    }

    /**
     * تقييم مكتمل من الأجزاء الثلاثة
     */
    private function complete(Employee $employee): void
    {
        $this->attend($employee);
        $this->rateDays($employee, 'excellent', ['2026-09-01']);
        $this->rateMonth($this->directorUser, $employee, ['manager_grades' => ['excellent', 'excellent']]);
    }

    /**
     * النتيجة الكاملة كما تراها الموارد البشرية
     */
    private function resultOf(Employee $employee): array
    {
        Sanctum::actingAs($this->hrUser);

        return $this->getJson(self::URL . "/employees/{$employee->id}?month=" . self::MONTH)->assertOk()->json('data');
    }
}
