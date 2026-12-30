<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Models\User;
use App\Modules\HR\Database\Seeders\HRPermissionsSeeder;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\SalaryFrequency;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\InternshipApplication;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Models\OvertimePolicy;
use App\Modules\HR\Models\PayGroup;
use App\Modules\HR\Models\SalaryRule;
use App\Modules\HR\Models\SalaryStructure;
use App\Modules\HR\Models\WorkingSchedule;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\ApiTestCase;

/**
 * كل عملية: صاحب صلاحيتها ينجح، وغيره يُرفض، والـ Super Admin ينجح دون منحه الصلاحية.
 */
class HrPermissionsTest extends ApiTestCase
{
    private int $sequence = 10000;

    public function test_each_operation_follows_its_own_permission(): void
    {
        $this->seed(HRPermissionsSeeder::class);

        $payGroup = PayGroup::create(['name' => 'شهري', 'frequency' => SalaryFrequency::Monthly]);
        $schedule = WorkingSchedule::create(['name' => 'صباحي', 'type' => 'fixed', 'cycle_days' => 7]);
        $applicant = fn (string $action) => "internship-applications/{$this->application()->id}/{$action}";

        // الصلاحية => [صلاحية قريبة لا تكفي، الطلب، رد النجاح]. 422 بلا بيانات تعني أنه تجاوز فحص الصلاحية
        $operations = [
            'hr.pay_groups.manage' => ['hr.pay_groups.view', fn () => $this->postJson('/api/hr/pay-groups'), 422],
            'hr.pay_periods.manage' => ['hr.pay_periods.view', fn () => $this->postJson('/api/hr/pay-periods/generate', ['pay_group_id' => $payGroup->id, 'year' => 2030 + $this->sequence++ % 10]), 201],
            'internet_vouchers.view' => ['hr.employees.view', fn () => $this->getJson('/api/hr/internet-vouchers'), 200],
            'internet_vouchers.assign' => ['internet_vouchers.view', fn () => $this->postJson('/api/hr/internet-vouchers/assign-manually'), 422],
            'internet_vouchers.import' => ['internet_vouchers.view', fn () => $this->postJson('/api/hr/internet-vouchers/import'), 422],
            'hr.employees.convert' => ['hr.employees.view', fn () => $this->postJson('/api/hr/internship-applications/1/convert'), 422],
            'hr.internship_applications.create' => ['hr.internship_applications.view_pending', fn () => $this->postJson('/api/hr/internship-applications/manual'), 422],
            'hr.internship_applications.interview' => ['hr.internship_applications.view_pending', fn () => $this->postJson('/api/hr/' . $applicant('interview'), ['interview_date' => '2027-01-10']), 200],
            'hr.internship_applications.reject' => ['hr.internship_applications.approve', fn () => $this->postJson('/api/hr/' . $applicant('reject')), 200],
            'hr.internship_applications.approve' => ['hr.internship_applications.reject', fn () => $this->postJson('/api/hr/' . $applicant('approve'), [
                'working_schedule_id'   => $schedule->id,
                'basic_salary'          => 0,
                'internship_start_date' => '2027-01-01',
                'internship_end_date'   => '2027-03-31',
            ]), 200],
        ];

        $superAdmin = User::factory()->create()->assignRole('Super Admin');

        foreach ($operations as $permission => [$notEnough, $request, $success]) {
            Sanctum::actingAs($this->userWith($notEnough));
            $this->assertSame(403, $request()->status(), "{$permission}: مُنع من لا يملكها");

            Sanctum::actingAs($this->userWith($permission));
            $this->assertSame($success, $request()->status(), "{$permission}: نجح صاحبها");

            Sanctum::actingAs($superAdmin);
            $this->assertSame($success, $request()->status(), "{$permission}: نجح الـ Super Admin");
        }

        $this->checkFormLists();
        $this->checkPendingLoans();
    }

    /** من يدير العقود أو المدخلات يقرأ قوائم نموذجه دون أن يعدّلها */
    private function checkFormLists(): void
    {
        $lists = [
            'salary-structures' => SalaryStructure::class,
            'salary-rules'      => SalaryRule::class,
            'pay-groups'        => PayGroup::class,
            'working-schedules' => WorkingSchedule::class,
            'overtime-policies' => OvertimePolicy::class,
        ];

        Sanctum::actingAs($user = $this->userWith('hr.contracts.manage'));
        foreach ($lists as $list => $model) {
            $this->getJson("/api/hr/{$list}")->assertOk();
            $this->assertFalse($user->can('create', $model), "{$list}: قراءة فقط");
        }

        Sanctum::actingAs($this->userWith('hr.payroll_inputs.manage'));
        $this->getJson('/api/hr/salary-rules')->assertOk();
        $this->getJson('/api/hr/salary-structures')->assertForbidden();
    }

    /** من يدير السلف يضيف طلباً ويلغيه وهو معلّق فقط، والإجازات بالقاعدة نفسها */
    private function checkPendingLoans(): void
    {
        $employee = Employee::create([
            'full_name'       => 'موظف',
            'employee_number' => 'EMP-P1',
            'join_date'       => '2026-01-01',
            'status'          => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
        ]);
        $request = ['employee_id' => $employee->id, 'amount' => 100, 'reason' => 'علاج', 'deduction_start_date' => '2027-02-01', 'installments_count' => 1];

        Sanctum::actingAs($this->userWith('hr.loans.manage'));
        $loan = fn () => $this->postJson('/api/hr/loans', $request)->assertCreated()->json('data.id');

        $this->deleteJson('/api/hr/loans/' . $loan())->assertOk();

        $approved = $loan();
        Loan::whereKey($approved)->update(['status' => 'approved']);
        $this->deleteJson("/api/hr/loans/{$approved}")->assertForbidden();

        Sanctum::actingAs($this->userWith('hr.leaves.manage'));
        $this->postJson('/api/hr/leave-requests')->assertUnprocessable();
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findByName($permission, 'api'));

        return $user->fresh();
    }

    private function application(): InternshipApplication
    {
        $number = $this->sequence++;

        return InternshipApplication::create([
            'application_type' => 'internship',
            'source'           => 'manual',
            'full_name'        => 'متقدم',
            'phone'            => "09000{$number}",
            'tracking_code'    => (string) $number,
            'status'           => 'pending',
        ]);
    }
}
