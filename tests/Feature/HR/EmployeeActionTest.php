<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Models\User;
use App\Modules\HR\Database\Seeders\HRPermissionsSeeder;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\PayPeriod;
use App\Modules\HR\Models\Position;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

/**
 * الإجراءات الوظيفية: النقل والترقية وإنهاء الخدمة والعودة. اليوم 5 أكتوبر 2026، وفترات الراتب شهرية.
 */
class EmployeeActionTest extends ApiTestCase
{
    private const APPROVER = ['hr.employee_actions.view', 'hr.employee_actions.create', 'hr.employee_actions.approve'];

    private int $sequence = 1;

    private Department $sales;
    private Department $branch;
    private Position $clerk;
    private Position $manager;
    private PayGroup $payGroup;
    private Employee $worker;
    private User $hrUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
        $this->seed(HRPermissionsSeeder::class);

        $this->sales = Department::create(['name' => 'المبيعات']);
        $this->branch = Department::create(['name' => 'فرع بحري', 'type' => 'branch']);
        $this->clerk = Position::create(['name' => 'موظف', 'level' => 1]);
        $this->manager = Position::create(['name' => 'رئيس قسم', 'level' => 3]);

        $this->payGroup = PayGroup::create(['name' => 'شهري', 'frequency' => SalaryFrequency::Monthly, 'is_active' => true]);
        foreach ([9, 10, 11] as $month) {
            $start = Carbon::create(2026, $month, 1);
            PayPeriod::create([
                'pay_group_id' => $this->payGroup->id,
                'name'         => "فترة {$month}",
                'start_date'   => $start->toDateString(),
                'end_date'     => $start->copy()->endOfMonth()->toDateString(),
                'status'       => 'open',
            ]);
        }

        $this->hrUser = $this->userWith(...self::APPROVER, ...['hr.contracts.view', 'hr.contracts.manage']);
        $this->worker = $this->employee('الموظف');
        $this->contract($this->worker);
    }

    // --- النقل ---

    public function test_an_approved_transfer_moves_the_employee_and_keeps_the_history(): void
    {
        $action = $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->branch->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('data.changes.0.from', 'المبيعات')
            ->assertJsonPath('data.changes.0.to', 'فرع بحري')
            ->assertJsonCount(1, 'data.changes')
            ->json('data');

        $this->assertSame($this->branch->id, $this->worker->fresh()->department_id);
        $this->assertSame($this->clerk->id, $this->worker->fresh()->position_id);

        $this->getJson("/api/hr/employees/{$this->worker->id}/actions")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $action['number']);
        $this->getJson('/api/hr/employee-actions?type=transfer&search=' . urlencode('الموظف'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/hr/employee-actions?type=promotion')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_transfer_to_the_same_department_is_refused(): void
    {
        $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->sales->id])
            ->assertUnprocessable()->assertJsonValidationErrors('to_department_id');
        $this->record($this->worker, ['type' => 'transfer'])
            ->assertUnprocessable()->assertJsonValidationErrors('to_department_id');

        $this->assertSame(0, EmployeeAction::count());
    }

    public function test_a_future_transfer_waits_for_its_date_and_runs_by_itself(): void
    {
        $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->branch->id, 'effective_date' => '2026-10-20'])
            ->assertCreated()->assertJsonPath('data.status', 'approved');

        $this->artisan('hr:execute-employee-actions')->assertSuccessful();
        $this->assertSame($this->sales->id, $this->worker->fresh()->department_id);

        $this->travelTo(Carbon::parse('2026-10-20 00:30:00'));
        $this->artisan('hr:execute-employee-actions')->assertSuccessful();
        $this->assertSame($this->branch->id, $this->worker->fresh()->department_id);
    }

    public function test_the_team_and_the_supervised_departments_go_to_others_and_come_back_on_cancel(): void
    {
        $member = $this->employee('تابع', ['manager_id' => $this->worker->id]);
        $replacement = $this->employee('البديل');
        $this->sales->supervisors()->attach($this->worker);

        $id = $this->record($this->worker, [
            'type' => 'transfer', 'to_department_id' => $this->branch->id,
            'team_manager_id' => $replacement->id, 'ends_supervision' => true,
        ])->assertCreated()->json('data.id');

        $this->assertSame($replacement->id, $member->fresh()->manager_id);
        $this->assertSame(0, $this->worker->supervisedDepartments()->count());

        $this->postJson("/api/hr/employee-actions/{$id}/cancel", ['reason' => 'خطأ'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame($this->sales->id, $this->worker->fresh()->department_id);
        $this->assertSame($this->worker->id, $member->fresh()->manager_id);
        $this->assertSame(1, $this->worker->supervisedDepartments()->count());
    }

    // --- الاعتماد ---

    public function test_who_cannot_approve_only_sends_the_request(): void
    {
        $clerk = $this->userWith('hr.employee_actions.view', 'hr.employee_actions.create');
        $data = ['type' => 'transfer', 'to_department_id' => $this->branch->id];

        $this->record($this->worker, $data, $clerk)->assertForbidden();
        $id = $this->record($this->worker, ['approve' => false] + $data, $clerk)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.can.approve', false)->json('data.id');
        $this->postJson("/api/hr/employee-actions/{$id}/approve")->assertForbidden();
        $this->assertSame($this->sales->id, $this->worker->fresh()->department_id);

        Sanctum::actingAs($this->hrUser);
        $this->postJson("/api/hr/employee-actions/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertSame($this->branch->id, $this->worker->fresh()->department_id);
    }

    public function test_a_rejected_request_changes_nothing_and_needs_a_reason(): void
    {
        $id = $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->branch->id, 'approve' => false])->json('data.id');

        $this->postJson("/api/hr/employee-actions/{$id}/reject")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/hr/employee-actions/{$id}/reject", ['reason' => 'لا حاجة'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame($this->sales->id, $this->worker->fresh()->department_id);
    }

    public function test_an_employee_has_one_open_action_at_a_time(): void
    {
        $data = ['type' => 'transfer', 'to_department_id' => $this->branch->id, 'approve' => false];
        $this->record($this->worker, $data)->assertCreated();

        $this->record($this->worker, $data)->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->getJson("/api/hr/employees/{$this->worker->id}/actions/context")->assertOk()
            ->assertJsonPath('data.open_action.type_label', 'نقل');
    }

    public function test_nobody_approves_an_action_on_his_own_file(): void
    {
        $this->worker->update(['user_id' => $this->hrUser->id]);
        $data = ['type' => 'promotion', 'to_position_id' => $this->manager->id];

        $this->record($this->worker, $data)->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame(0, EmployeeAction::count());

        $id = $this->record($this->worker, ['approve' => false] + $data)->assertCreated()->assertJsonPath('data.can.approve', false)->json('data.id');
        $this->postJson("/api/hr/employee-actions/{$id}/approve")->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame($this->clerk->id, $this->worker->fresh()->position_id);
    }

    // --- الترقية ---

    public function test_a_promotion_with_a_raise_starts_a_new_contract_from_a_pay_period_start(): void
    {
        $data = ['type' => 'promotion', 'to_position_id' => $this->manager->id, 'to_salary' => 1500];

        $this->record($this->worker, ['effective_date' => '2026-10-15'] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors('effective_date');
        $id = $this->record($this->worker, ['effective_date' => '2026-10-01'] + $data)
            ->assertCreated()->assertJsonPath('data.status', 'executed')->json('data.id');

        $worker = $this->worker->fresh();
        $this->assertSame($this->manager->id, $worker->position_id);
        [$old, $new] = Contract::where('employee_id', $worker->id)->orderBy('id')->get()->all();
        $this->assertFalse($old->is_active);
        $this->assertSame('2026-09-30', $old->end_date->toDateString());
        $this->assertTrue($new->is_active);
        $this->assertSame('2026-10-01', $new->start_date->toDateString());
        $this->assertEquals(1500, $new->basic_salary);
        $this->assertSame($old->pay_group_id, $new->pay_group_id);

        // الإلغاء يعيد العقد القديم وحده
        $this->postJson("/api/hr/employee-actions/{$id}/cancel", ['reason' => 'خطأ'])->assertOk();
        $current = Contract::where('employee_id', $worker->id)->get();
        $this->assertCount(1, $current);
        $this->assertTrue($current[0]->is_active);
        $this->assertNull($current[0]->end_date);
        $this->assertSame($this->clerk->id, $this->worker->fresh()->position_id);
    }

    public function test_the_salary_is_hidden_and_locked_without_the_contracts_permission(): void
    {
        $this->record($this->worker, ['type' => 'promotion', 'to_salary' => 1500, 'effective_date' => '2026-11-01'])->assertCreated();

        $viewer = $this->userWith('hr.employee_actions.view', 'hr.employee_actions.create');
        Sanctum::actingAs($viewer);
        $this->getJson("/api/hr/employees/{$this->worker->id}/actions")->assertOk()->assertJsonCount(0, 'data.0.changes');
        $this->getJson("/api/hr/employees/{$this->worker->id}/actions/context")->assertOk()
            ->assertJsonPath('data.employee.salary', null)
            ->assertJsonPath('data.can_set_salary', false)
            ->assertJsonPath('data.dues.loans', null);

        $other = $this->employee('آخر');
        $this->contract($other);
        $this->record($other, ['type' => 'promotion', 'to_salary' => 1500, 'effective_date' => '2026-11-01', 'approve' => false], $viewer)
            ->assertUnprocessable()->assertJsonValidationErrors('to_salary');
    }

    public function test_only_the_last_executed_action_is_cancelled(): void
    {
        $first = $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->branch->id])->json('data.id');
        $this->record($this->worker, ['type' => 'promotion', 'to_position_id' => $this->manager->id])->assertCreated();

        $this->postJson("/api/hr/employee-actions/{$first}/cancel", ['reason' => 'خطأ'])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame($this->branch->id, $this->worker->fresh()->department_id);
    }

    // --- إنهاء الخدمة والعودة ---

    public function test_the_employee_leaves_the_day_after_his_last_day_and_his_account_stops(): void
    {
        $account = User::factory()->create();
        $this->worker->update(['user_id' => $account->id]);

        $id = $this->leave($this->worker, ['switches_account' => true])->assertCreated()->assertJsonPath('data.status', 'approved')->json('data.id');

        // آخر يوم عمل يوم كامل، والعقد ينتهي معه
        $this->artisan('hr:execute-employee-actions')->assertSuccessful();
        $this->assertSame(EmployeeStatus::InService, $this->worker->fresh()->status);
        $this->assertSame('active', $account->fresh()->status);
        $this->assertSame('2026-10-05', Contract::where('employee_id', $this->worker->id)->sole()->end_date->toDateString());

        $this->travelTo(Carbon::parse('2026-10-06 00:30:00'));
        $this->artisan('hr:execute-employee-actions')->assertSuccessful();
        $this->assertSame(EmployeeStatus::EndOfService, $this->worker->fresh()->status);
        $this->assertSame('suspended', $account->fresh()->status);
        $this->assertFalse(Contract::where('employee_id', $this->worker->id)->sole()->is_active);

        Sanctum::actingAs($this->hrUser);
        $this->postJson("/api/hr/employee-actions/{$id}/cancel", ['reason' => 'تراجع'])->assertOk();
        $this->assertSame(EmployeeStatus::InService, $this->worker->fresh()->status);
        $this->assertSame('active', $account->fresh()->status);
        $contract = Contract::where('employee_id', $this->worker->id)->sole();
        $this->assertTrue($contract->is_active);
        $this->assertNull($contract->end_date);
    }

    public function test_leaving_waits_until_custodies_are_received(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
        Sanctum::actingAs($superAdmin);
        $custody = $this->postJson('/api/hr/custodies', ['item_name' => 'لابتوب', 'employee_id' => $this->worker->id])->assertCreated()->json('data.id');

        $id = $this->leave($this->worker)->assertCreated()->json('data.id');
        $this->travelTo(Carbon::parse('2026-10-06 00:30:00'));
        $this->artisan('hr:execute-employee-actions')->assertSuccessful();
        $this->assertSame(EmployeeStatus::InService, $this->worker->fresh()->status);
        $this->getJson("/api/hr/employee-actions/{$id}")->assertOk()->assertJsonPath('data.can.execute', true);
        $this->assertNotNull(EmployeeAction::find($id)->execution_error);

        Sanctum::actingAs($superAdmin);
        $this->postJson("/api/hr/custodies/{$custody}/return", [])->assertOk();
        $this->postJson("/api/hr/employee-actions/{$id}/execute")->assertOk()
            ->assertJsonPath('data.status', 'executed')->assertJsonPath('data.execution_error', null);
        $this->assertSame(EmployeeStatus::EndOfService, $this->worker->fresh()->status);
    }

    public function test_who_left_can_only_be_reinstated(): void
    {
        $this->record($this->worker, ['type' => 'reinstatement'])->assertUnprocessable()->assertJsonValidationErrors('type');

        $this->leave($this->worker, ['effective_date' => '2026-10-04'])->assertCreated()->assertJsonPath('data.status', 'executed');
        $this->record($this->worker, ['type' => 'transfer', 'to_department_id' => $this->branch->id])
            ->assertUnprocessable()->assertJsonValidationErrors('type');

        $this->record($this->worker, ['type' => 'reinstatement', 'to_department_id' => $this->branch->id])
            ->assertCreated()->assertJsonPath('data.status', 'executed');
        $worker = $this->worker->fresh();
        $this->assertSame(EmployeeStatus::InService, $worker->status);
        $this->assertSame($this->branch->id, $worker->department_id);
    }

    public function test_a_disciplinary_dismissal_is_recorded_and_cancelled_from_its_own_log(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
        Sanctum::actingAs($superAdmin);

        $penalty = EmployeeDisciplinaryAction::create([
            'number' => 'DA-1', 'employee_id' => $this->worker->id, 'step_order' => 1, 'violation_date' => '2026-10-05',
            'violation_type_id' => ViolationType::create(['name' => 'غياب', 'code' => 'ABSENCE'])->id,
            'action_type' => ViolationEscalationRule::ACTION_TERMINATION, 'status' => 'pending',
        ]);
        $this->postJson("/api/hr/disciplinary-actions/{$penalty->id}/approve")->assertOk();

        $action = EmployeeAction::where('disciplinary_action_id', $penalty->id)->sole();
        $this->assertSame(EmployeeStatus::Dismissed, $this->worker->fresh()->status);
        $this->getJson("/api/hr/employee-actions/{$action->id}")->assertOk()
            ->assertJsonPath('data.exit_reason_label', 'فصل')->assertJsonPath('data.can.cancel', false);
        $this->postJson("/api/hr/employee-actions/{$action->id}/cancel", ['reason' => 'تراجع'])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame(EmployeeStatus::Dismissed, $this->worker->fresh()->status);
    }

    // --- نموذج بيانات الموظف ---

    public function test_the_employee_form_does_not_move_or_end_anyone(): void
    {
        Sanctum::actingAs($this->userWith('hr.employees.update'));
        $save = fn (array $changes): TestResponse => $this->putJson("/api/hr/employees/{$this->worker->id}", $changes + [
            'full_name'       => 'الموظف',
            'join_date'       => '2025-01-01',
            'employment_type' => EmploymentType::FullTime->value,
            'payment_method'  => PaymentMethod::Bank->value,
            'status'          => EmployeeStatus::InService->value,
            'department_id'   => $this->sales->id,
            'position_id'     => $this->clerk->id,
        ]);

        $save(['department_id' => $this->branch->id])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $save(['position_id' => $this->manager->id])->assertUnprocessable()->assertJsonValidationErrors('position_id');
        $save(['status' => EmployeeStatus::EndOfService->value])->assertUnprocessable()->assertJsonValidationErrors('status');
        $save(['full_name' => 'الاسم الجديد'])->assertOk();

        // الفارغ يُملأ أول مرة من النموذج
        $this->worker->update(['position_id' => null]);
        $save([])->assertOk();
        $this->assertSame($this->clerk->id, $this->worker->fresh()->position_id);
    }

    // --- أدوات ---

    private function record(Employee $employee, array $data, ?User $user = null): TestResponse
    {
        Sanctum::actingAs($user ?? $this->hrUser);

        return $this->postJson("/api/hr/employees/{$employee->id}/actions", $data + ['effective_date' => '2026-10-05', 'approve' => true]);
    }

    private function leave(Employee $employee, array $data = []): TestResponse
    {
        return $this->record($employee, $data + ['type' => 'termination', 'exit_reason' => 'resignation']);
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findByName($name, 'api'), $permissions));

        return $user->fresh();
    }

    private function employee(string $name, array $attributes = []): Employee
    {
        return Employee::create($attributes + [
            'full_name'       => $name,
            'employee_number' => sprintf('EMP-E%04d', $this->sequence++),
            'join_date'       => '2025-01-01',
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method'  => PaymentMethod::Bank,
            'department_id'   => $this->sales->id,
            'position_id'     => $this->clerk->id,
        ]);
    }

    private function contract(Employee $employee): Contract
    {
        return Contract::create([
            'employee_id'  => $employee->id,
            'pay_group_id' => $this->payGroup->id,
            'basic_salary' => 1000,
            'start_date'   => '2026-01-01',
            'is_active'    => true,
        ]);
    }
}
