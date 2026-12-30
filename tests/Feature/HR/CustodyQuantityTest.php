<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Modules\HR\Database\Seeders\HRPermissionsSeeder;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\PaymentMethod;
use App\Modules\HR\Models\Custody;
use App\Modules\HR\Models\CustodyHolding;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use App\Modules\HR\Models\ViolationEscalationRule;
use App\Modules\HR\Models\ViolationType;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Purchasing\Models\PurchaseIssue;
use App\Modules\Purchasing\Services\PurchaseIssueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

/**
 * العهدة صنف بكمية: تدخل المخزن مرة واحدة، وتُسلَّم وتُستلم بالعدد، وتُعرف كلها عند كل موظف
 */
class CustodyQuantityTest extends ApiTestCase
{
    protected int $employeeSeq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']));
        $this->actingAsAdmin();
    }

    // --- الإضافة إلى المخزن ---

    public function test_new_custody_enters_the_store_with_its_whole_quantity(): void
    {
        $custody = $this->custody('تيشيرت', 12, ['estimated_value' => 100]);

        $this->assertPlaces($custody['id'], ['available' => 12]);
        $this->assertSame('available', $custody['status']);

        $this->getJson('/api/hr/custodies/summary')->assertOk()
            ->assertJsonPath('data.available_count', 12)
            ->assertJsonPath('data.assigned_count', 0);
        $this->assertEquals(1200, $this->getJson('/api/hr/custodies/summary')->json('data.total_estimated_value'));
    }

    public function test_part_of_a_new_custody_can_be_delivered_while_adding_it(): void
    {
        $employee = $this->employee();
        $custody = $this->custody('أنبوبة غاز', 20, ['employee_id' => $employee->id, 'assign_quantity' => 3]);

        $this->assertPlaces($custody['id'], ['available' => 17, 'assigned' => 3]);
        $this->assertSame('distributed', $custody['status']);
    }

    public function test_client_that_does_not_send_a_quantity_still_adds_one_piece(): void
    {
        $employee = $this->employee();
        $custody = $this->postJson('/api/hr/custodies', ['item_name' => 'دريل', 'employee_id' => $employee->id])
            ->assertCreated()->json('data');

        $this->assertSame(1, $custody['quantity']);
        $this->assertSame('assigned', $custody['status']);
        $this->assertSame($employee->id, $custody['employee_id']);

        $this->postJson("/api/hr/custodies/{$custody['id']}/return", [])->assertOk()
            ->assertJsonPath('data.status', 'available');
    }

    public function test_serial_numbers_create_one_custody_for_each_piece(): void
    {
        $this->postJson('/api/hr/custodies', ['item_name' => 'لابتوب', 'serial_numbers' => ['A1', 'A2', 'A3']])
            ->assertCreated()->assertJsonCount(3, 'data');
        $this->assertSame(['A1', 'A2', 'A3'], Custody::orderBy('id')->pluck('reference_number')->all());
        $this->assertSame(3, Custody::pluck('code')->unique()->count());

        $this->postJson('/api/hr/custodies', ['item_name' => 'لابتوب', 'serial_numbers' => ['B1', 'B1']])->assertStatus(422);
        $this->postJson('/api/hr/custodies', ['item_name' => 'لابتوب', 'reference_number' => 'C1', 'quantity' => 2])->assertStatus(422);
        $this->assertSame(3, Custody::count());
    }

    // --- التسليم والاستلام ---

    public function test_pieces_are_delivered_and_received_by_number(): void
    {
        $employee = $this->employee();
        $id = $this->custody('تيشيرت', 12)['id'];

        $this->assign($id, $employee, 2)->assertOk();
        $this->assertPlaces($id, ['available' => 10, 'assigned' => 2]);

        $this->postJson("/api/hr/custodies/{$id}/return", ['quantity' => 1])->assertOk();
        $this->assertPlaces($id, ['available' => 11, 'assigned' => 1]);

        // السجل يعرض اسم من نفّذ الحركة
        $this->getJson("/api/hr/custodies/{$id}")->assertOk()
            ->assertJsonPath('data.logs.0.performer.name', $this->adminUser->full_name)
            ->assertJsonPath('data.creator.name', $this->adminUser->full_name);
    }

    public function test_delivery_beyond_the_store_is_refused_and_changes_nothing(): void
    {
        $id = $this->custody('تيشيرت', 3)['id'];

        $this->assign($id, $this->employee(), 4)->assertStatus(422);
        $this->assign($id, $this->employee(), 0)->assertStatus(422);

        $this->assertPlaces($id, ['available' => 3]);
    }

    public function test_deliveries_on_different_dates_stay_separate_and_must_be_chosen_on_return(): void
    {
        $employee = $this->employee();
        $id = $this->custody('تيشيرت', 12)['id'];
        $this->assign($id, $employee, 1, '2026-01-10')->assertOk();
        $this->assign($id, $employee, 2, '2026-01-10')->assertOk();
        $this->assign($id, $employee, 1, '2026-06-10')->assertOk();

        $held = CustodyHolding::heldBy($employee->id)->orderBy('received_date')->get();
        $this->assertSame([3, 1], $held->pluck('quantity')->all());

        $this->postJson("/api/hr/custodies/{$id}/return", ['quantity' => 1])->assertStatus(422);
        $this->postJson("/api/hr/custodies/{$id}/return", ['quantity' => 1, 'holding_id' => $held[1]->id])->assertOk();
        $this->assertPlaces($id, ['available' => 9, 'assigned' => 3]);
    }

    public function test_pieces_move_between_employees_and_through_maintenance_damage_and_loss(): void
    {
        [$first, $second] = [$this->employee(), $this->employee()];
        $id = $this->custody('سماعة', 6, ['employee_id' => $first->id])['id'];

        $this->postJson("/api/hr/custodies/{$id}/transfer", ['to_employee_id' => $second->id, 'quantity' => 2])->assertOk();
        $held = fn (Employee $employee): int => (int) CustodyHolding::heldBy($employee->id)->sum('quantity');
        $this->assertSame([4, 2], [$held($first), $held($second)]);

        $from = CustodyHolding::heldBy($first->id)->value('id');
        $this->postJson("/api/hr/custodies/{$id}/maintenance-in", ['holding_id' => $from, 'quantity' => 1])->assertOk();
        $this->postJson("/api/hr/custodies/{$id}/mark-damaged", ['holding_id' => $from, 'quantity' => 1])->assertOk();
        $this->postJson("/api/hr/custodies/{$id}/mark-lost", ['holding_id' => $from, 'quantity' => 1])->assertOk();
        $this->assertPlaces($id, ['assigned' => 3, 'in_maintenance' => 1, 'damaged' => 1, 'lost' => 1]);

        $this->postJson("/api/hr/custodies/{$id}/maintenance-out", ['target_status' => 'available'])->assertOk();
        $this->assertPlaces($id, ['available' => 1, 'assigned' => 3, 'damaged' => 1, 'lost' => 1]);

        $this->getJson('/api/hr/custodies?status=damaged_or_lost')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/hr/custodies?status=in_maintenance')->assertOk()->assertJsonCount(0, 'data');
    }

    // --- زيادة الكمية وتصحيحها ---

    public function test_quantity_grows_and_is_corrected_from_the_store_only(): void
    {
        $id = $this->custody('تيشيرت', 12, ['employee_id' => $this->employee()->id, 'assign_quantity' => 5])['id'];

        $this->postJson("/api/hr/custodies/{$id}/quantity", ['mode' => 'add', 'quantity' => 8])->assertOk();
        $this->assertPlaces($id, ['available' => 15, 'assigned' => 5]);

        $this->postJson("/api/hr/custodies/{$id}/quantity", ['mode' => 'correct', 'quantity' => 6])->assertOk();
        $this->assertPlaces($id, ['available' => 1, 'assigned' => 5]);

        $this->postJson("/api/hr/custodies/{$id}/quantity", ['mode' => 'correct', 'quantity' => 4])->assertStatus(422);
        $this->assertPlaces($id, ['available' => 1, 'assigned' => 5]);
    }

    public function test_an_item_added_before_is_found_by_name_however_it_is_spelled(): void
    {
        $gas = $this->custody('أنبوبة غاز', 20)['id'];
        $this->custody('أنبوبة برقم', 1, ['reference_number' => 'SN-1']);
        $this->custody('تيشيرت', 5, ['employee_id' => $this->employee('أنبوبة علي')->id]);

        foreach (['أنبوبة', 'انبوبه', 'انبوبة غاز'] as $typed) {
            $this->getJson('/api/hr/custodies?similar_name=' . urlencode($typed))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $gas);
        }
        $this->getJson('/api/hr/custodies?similar_name=' . urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
    }

    // --- عهد الموظف كلها ---

    public function test_several_items_are_delivered_together_or_not_at_all(): void
    {
        $employee = $this->employee();
        $shirts = $this->custody('تيشيرت', 12)['id'];
        $phones = $this->custody('تليفون', 1)['id'];

        $this->postJson("/api/hr/employees/{$employee->id}/custodies/assign", ['lines' => [
            ['custody_id' => $shirts, 'quantity' => 2], ['custody_id' => $phones, 'quantity' => 5],
        ]])->assertStatus(422);
        $this->assertPlaces($shirts, ['available' => 12]);

        $this->postJson("/api/hr/employees/{$employee->id}/custodies/assign", ['lines' => [
            ['custody_id' => $shirts, 'quantity' => 2], ['custody_id' => $phones, 'quantity' => 1],
        ]])->assertOk()->assertJsonPath('data.active_custodies_count', 3)->assertJsonCount(2, 'data.holdings');
    }

    public function test_searching_an_employee_name_shows_only_what_they_hold(): void
    {
        $osman = $this->employee('عثمان الطيب');
        $this->custody('تيشيرت', 12, ['employee_id' => $osman->id, 'assign_quantity' => 1]);
        $this->custody('سماعة', 4, ['employee_id' => $this->employee('سارة علي')->id]);

        $this->getJson('/api/hr/custodies?search=' . urlencode('عثمان'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.item_name', 'تيشيرت');
    }

    public function test_everything_is_received_at_end_of_service_each_line_with_its_outcome(): void
    {
        $employee = $this->employee();
        $ids = [];
        foreach (['available', 'in_maintenance', 'damaged', 'lost', 'consumed'] as $outcome) {
            $ids[$outcome] = $this->custody($outcome, 2, ['employee_id' => $employee->id])['id'];
        }

        // لا تنتهي خدمته والعهد عنده: القرار معتمد وينتظر استلامها
        $exit = $this->postJson("/api/hr/employees/{$employee->id}/actions", [
            'type' => 'termination', 'exit_reason' => 'resignation', 'effective_date' => today()->subDay()->toDateString(), 'approve' => true,
        ])->assertCreated()->assertJsonPath('data.status', 'approved')->json('data');
        $this->assertStringContainsString('10', $exit['execution_error']);
        $this->assertSame(EmployeeStatus::InService, $employee->fresh()->status);

        $lines = collect($ids)->map(fn (int $id, string $outcome): array => [
            'holding_id' => CustodyHolding::where('custody_id', $id)->value('id'), 'quantity' => 2, 'outcome' => $outcome,
        ])->values()->all();
        $this->postJson("/api/hr/employees/{$employee->id}/custodies/receive", ['lines' => $lines])
            ->assertOk()->assertJsonPath('data.is_clear', true);

        foreach ($ids as $outcome => $id) {
            $this->assertPlaces($id, [$outcome === 'consumed' ? 'retired' : $outcome => 2]);
        }
        $this->assertDatabaseHas('hr_custody_logs', ['custody_id' => $ids['consumed'], 'action' => 'consumed', 'quantity' => 2, 'from_employee_id' => $employee->id]);

        $this->postJson("/api/hr/employee-actions/{$exit['id']}/execute")->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertSame(EmployeeStatus::EndOfService, $employee->fresh()->status);
    }

    public function test_one_item_is_delivered_to_several_employees_together_or_not_at_all(): void
    {
        [$first, $second, $third] = [$this->employee(), $this->employee(), $this->employee()];
        $id = $this->custody('تيشيرت', 12)['id'];
        $deliver = fn (array $lines) => $this->postJson("/api/hr/custodies/{$id}/assign-many", ['lines' => $lines]);

        $deliver([['employee_id' => $first->id, 'quantity' => 7], ['employee_id' => $second->id, 'quantity' => 6]])
            ->assertStatus(422)->assertJsonPath('message', 'مجموع الكميات (13) أكبر من الموجود في المخزن (12).');
        $deliver([['employee_id' => $first->id, 'quantity' => 1], ['employee_id' => $first->id, 'quantity' => 1]])->assertStatus(422);
        $this->assertPlaces($id, ['available' => 12]);

        $deliver([
            ['employee_id' => $first->id, 'quantity' => 2],
            ['employee_id' => $second->id, 'quantity' => 1],
            ['employee_id' => $third->id, 'quantity' => 9],
        ])->assertOk();

        $this->assertPlaces($id, ['assigned' => 12]);
        $this->assertSame([2, 1, 9], array_map(
            fn (Employee $employee): int => (int) CustodyHolding::heldBy($employee->id)->sum('quantity'),
            [$first, $second, $third]
        ));
    }

    public function test_an_item_is_received_from_its_holders_and_one_line_can_have_several_outcomes(): void
    {
        [$first, $second] = [$this->employee(), $this->employee()];
        $id = $this->custody('تيشيرت', 5, ['employee_id' => $first->id, 'assign_quantity' => 3])['id'];
        $this->assign($id, $second, 2)->assertOk();
        [$fromFirst, $fromSecond] = [CustodyHolding::heldBy($first->id)->value('id'), CustodyHolding::heldBy($second->id)->value('id')];
        $receive = fn (array $lines) => $this->postJson("/api/hr/custodies/{$id}/receive", ['lines' => $lines]);

        // مجموع الأجزاء أكبر مما عنده: لا يُحفظ شيء
        $receive([
            ['holding_id' => $fromFirst, 'quantity' => 2, 'outcome' => 'available'],
            ['holding_id' => $fromFirst, 'quantity' => 2, 'outcome' => 'lost'],
        ])->assertStatus(422);
        $this->assertPlaces($id, ['assigned' => 5]);

        $receive([
            ['holding_id' => $fromFirst, 'quantity' => 2, 'outcome' => 'available'],
            ['holding_id' => $fromFirst, 'quantity' => 1, 'outcome' => 'lost'],
            ['holding_id' => $fromSecond, 'quantity' => 1, 'outcome' => 'in_maintenance'],
        ])->assertOk();

        $this->assertPlaces($id, ['available' => 2, 'lost' => 1, 'in_maintenance' => 1, 'assigned' => 1]);
        $this->assertDatabaseHas('hr_custody_logs', ['custody_id' => $id, 'action' => 'maintenance_in', 'from_employee_id' => $second->id]);

        // ما في المخزن لا يُستلم من هنا
        $inStore = CustodyHolding::where('custody_id', $id)->where('status', 'available')->value('id');
        $receive([['holding_id' => $inStore, 'quantity' => 1, 'outcome' => 'lost']])->assertStatus(422);
    }

    public function test_a_movement_before_the_delivery_date_is_refused(): void
    {
        $employee = $this->employee();
        $id = $this->custody('تيشيرت', 2)['id'];
        $this->assign($id, $employee, 2, '2026-06-10')->assertOk();
        $line = ['holding_id' => CustodyHolding::heldBy($employee->id)->value('id'), 'quantity' => 2, 'outcome' => 'available'];
        $receive = fn (string $date) => $this->postJson("/api/hr/employees/{$employee->id}/custodies/receive", ['lines' => [$line], 'action_date' => $date]);

        $receive('2026-06-09')->assertStatus(422);
        $this->assertPlaces($id, ['assigned' => 2]);
        $receive('2026-06-10')->assertOk();
    }

    public function test_clearance_history_shows_what_was_lost_or_damaged_even_after_the_employee_is_clear(): void
    {
        $employee = $this->employee();
        $id = $this->custody('سماعة', 3, ['employee_id' => $employee->id, 'estimated_value' => 250])['id'];
        $holding = CustodyHolding::heldBy($employee->id)->value('id');
        $this->postJson("/api/hr/employees/{$employee->id}/custodies/receive", ['lines' => [
            ['holding_id' => $holding, 'quantity' => 2, 'outcome' => 'available'],
            ['holding_id' => $holding, 'quantity' => 1, 'outcome' => 'lost'],
        ]])->assertOk()->assertJsonMissingPath('data.settlements');

        $history = $this->getJson("/api/hr/employees/{$employee->id}/custody-clearance?with_history=1")->assertOk()
            ->assertJsonPath('data.is_clear', true)
            ->assertJsonCount(2, 'data.settlements')
            ->assertJsonPath('data.settlements.1.action', 'lost')
            ->assertJsonPath('data.settlements.1.quantity', 1)
            ->assertJsonPath('data.settlements.1.custody.item_name', 'سماعة');
        $this->assertEquals(250, $history->json('data.settlements.1.custody.estimated_value'));

        // حذف العهدة لا يخفي ما سُجل على الموظف
        $this->deleteJson("/api/hr/custodies/{$id}")->assertOk();
        $this->getJson("/api/hr/employees/{$employee->id}/custody-clearance?with_history=1")
            ->assertJsonPath('data.settlements.1.custody.item_name', 'سماعة');
    }

    public function test_custodies_of_another_employee_are_not_received_and_nothing_is_saved(): void
    {
        [$first, $second] = [$this->employee(), $this->employee()];
        $mine = $this->custody('تيشيرت', 1, ['employee_id' => $first->id])['id'];
        $other = $this->custody('سماعة', 1, ['employee_id' => $second->id])['id'];

        $this->postJson("/api/hr/employees/{$first->id}/custodies/receive", ['lines' => array_map(fn (int $id): array => [
            'holding_id' => CustodyHolding::where('custody_id', $id)->value('id'), 'quantity' => 1, 'outcome' => 'available',
        ], [$mine, $other])])->assertStatus(422);

        $this->assertPlaces($mine, ['assigned' => 1]);
        $this->assertPlaces($other, ['assigned' => 1]);
    }

    public function test_dismissal_is_approved_with_a_warning_about_held_custodies(): void
    {
        $employee = $this->employee();
        $this->custody('تيشيرت', 3, ['employee_id' => $employee->id]);
        $action = EmployeeDisciplinaryAction::create([
            'number' => 'DA-1', 'employee_id' => $employee->id, 'step_order' => 1, 'violation_date' => now()->toDateString(),
            'violation_type_id' => ViolationType::create(['name' => 'غياب', 'code' => 'ABSENCE'])->id,
            'action_type' => ViolationEscalationRule::ACTION_TERMINATION, 'status' => 'pending',
        ]);

        $this->postJson("/api/hr/disciplinary-actions/{$action->id}/approve")->assertOk()
            ->assertJsonPath('held_custodies_count', 3);
        $this->assertSame(EmployeeStatus::Dismissed, $employee->fresh()->status);
    }

    public function test_viewer_without_manage_permission_cannot_move_custodies(): void
    {
        $employee = $this->employee();
        $id = $this->custody('تيشيرت', 3)['id'];
        $this->seed(HRPermissionsSeeder::class);
        Role::findByName('Accountant', 'api')->givePermissionTo('hr.custodies.view');
        Sanctum::actingAs($this->accountantUser->fresh());

        $this->getJson("/api/hr/custodies/{$id}")->assertOk();
        $this->postJson("/api/hr/employees/{$employee->id}/custodies/assign", ['lines' => [['custody_id' => $id, 'quantity' => 1]]])->assertForbidden();
        $this->postJson("/api/hr/employees/{$employee->id}/custodies/receive", ['lines' => [['holding_id' => 1, 'quantity' => 1, 'outcome' => 'available']]])->assertForbidden();
        $this->postJson("/api/hr/custodies/{$id}/assign-many", ['lines' => [['employee_id' => $employee->id, 'quantity' => 1]]])->assertForbidden();
        $this->postJson("/api/hr/custodies/{$id}/receive", ['lines' => [['holding_id' => 1, 'quantity' => 1, 'outcome' => 'available']]])->assertForbidden();
        $this->postJson("/api/hr/custodies/{$id}/quantity", ['mode' => 'add', 'quantity' => 1])->assertForbidden();
    }

    // --- إذن الصرف المخزني ---

    public function test_purchase_issue_enters_the_custody_store_once_and_returns_to_stock_by_quantity(): void
    {
        $issue = $this->issue(20);

        $custody = $this->postJson('/api/hr/custodies/from-purchase-issue', ['purchase_issue_id' => $issue->id])
            ->assertCreated()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertPlaces($custody['id'], ['available' => 20]);
        $this->postJson('/api/hr/custodies/from-purchase-issue', ['purchase_issue_id' => $issue->id])->assertStatus(422);

        $this->postJson("/api/hr/custodies/{$custody['id']}/quantity", ['mode' => 'add', 'quantity' => 1])->assertStatus(422);

        $this->postJson("/api/hr/custodies/{$custody['id']}/return", ['return_to_warehouse' => true, 'quantity' => 5])->assertOk();
        $this->assertPlaces($custody['id'], ['available' => 15, 'returned_to_warehouse' => 5]);
        $this->assertEquals(5, StockMovement::where('reference_type', (new Custody)->getMorphClass())
            ->where('reference_id', $custody['id'])->sum('quantity'));
    }

    public function test_purchase_issue_can_go_straight_to_an_employee(): void
    {
        $employee = $this->employee();

        $id = $this->postJson('/api/hr/custodies/from-purchase-issue', [
            'purchase_issue_id' => $this->issue(4)->id, 'employee_id' => $employee->id,
        ])->assertCreated()->json('data.0.id');

        $this->assertPlaces($id, ['assigned' => 4]);
    }

    public function test_issue_with_a_fraction_is_refused(): void
    {
        $this->postJson('/api/hr/custodies/from-purchase-issue', ['purchase_issue_id' => $this->issue(2.5)->id])->assertStatus(422);
        $this->assertSame(0, Custody::count());
    }

    public function test_registered_issue_cannot_be_cancelled_or_reduced_below_its_custodies(): void
    {
        $issue = $this->issue(5);
        $this->postJson('/api/hr/custodies/from-purchase-issue', ['purchase_issue_id' => $issue->id])->assertCreated();
        $item = $issue->items->first();
        $service = app(PurchaseIssueService::class);
        $edit = fn (float $quantity) => $service->update($issue->fresh(), ['items' => [[
            'id' => $item->id, 'product_id' => $item->product_id, 'product_unit_id' => $item->product_unit_id, 'quantity' => $quantity,
        ]]], $this->adminUser->id);

        $this->assertThrows(fn () => $service->cancelIssue($issue->fresh(), $this->adminUser->id), ValidationException::class);
        $this->assertThrows(fn () => $edit(4), ValidationException::class);

        $edit(7);
        $this->assertSame($item->id, (int) Custody::value('purchase_issue_item_id'));
        $this->postJson('/api/hr/custodies/from-purchase-issue', ['purchase_issue_id' => $issue->id])
            ->assertCreated()->assertJsonPath('data.0.quantity', 2);
    }

    // --- العهد المسجلة قبل التحديث ---

    public function test_old_custodies_keep_their_place_after_the_migration(): void
    {
        $employee = $this->employee();
        $old = fn (array $data): int => DB::table('hr_custodies')->insertGetId($data + [
            'code' => 'OLD-' . uniqid(), 'item_name' => 'قديمة', 'condition' => 'good', 'source_type' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $held = $old(['status' => 'assigned', 'employee_id' => $employee->id, 'received_date' => '2025-03-01']);
        $stored = $old(['status' => 'available']);

        $migration = require app_path('Modules/HR/Database/Migrations/2026_12_30_044002_move_hr_custodies_to_holdings.php');
        $migration->up();
        $migration->up(); // التكرار لا يضاعف الكمية

        $this->assertPlaces($held, ['assigned' => 1]);
        $this->assertPlaces($stored, ['available' => 1]);
        $this->getJson("/api/hr/employees/{$employee->id}/custody-clearance")->assertOk()
            ->assertJsonPath('data.active_custodies_count', 1)
            ->assertJsonPath('data.holdings.0.received_date', '2025-03-01');
    }

    // --- أدوات ---

    protected function custody(string $name, int $quantity, array $extra = []): array
    {
        return $this->postJson('/api/hr/custodies', ['item_name' => $name, 'quantity' => $quantity] + $extra)
            ->assertCreated()->json('data');
    }

    protected function assign(int $custodyId, Employee $employee, int $quantity, ?string $date = null)
    {
        return $this->postJson("/api/hr/custodies/{$custodyId}/assign", [
            'employee_id' => $employee->id, 'quantity' => $quantity, 'action_date' => $date,
        ]);
    }

    /**
     * أين القطع الآن، ومجموعها يساوي كمية العهدة دائماً
     */
    protected function assertPlaces(int $custodyId, array $expected): void
    {
        $actual = CustodyHolding::where('custody_id', $custodyId)->get()
            ->groupBy(fn (CustodyHolding $holding): string => $holding->status->value)
            ->map(fn ($holdings): int => (int) $holdings->sum('quantity'))->all();

        $this->assertEquals($expected, $actual);
        $this->assertSame(array_sum($expected), Custody::findOrFail($custodyId)->quantity);
    }

    protected function employee(string $name = 'موظف تجريبي'): Employee
    {
        return Employee::create([
            'full_name' => $name,
            'employee_number' => sprintf('EMP-C%04d', $this->employeeSeq++),
            'join_date' => '2025-01-01',
            'status' => EmployeeStatus::InService,
            'employment_type' => EmploymentType::FullTime,
            'payment_method' => PaymentMethod::Bank,
        ]);
    }

    protected function issue(float $quantity): PurchaseIssue
    {
        $product = Product::create([
            'name' => 'أنبوبة غاز', 'sku' => 'SKU-' . uniqid(), 'type' => 'storable', 'inventory_policy' => 'standard',
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => 50, 'is_active' => true,
        ]);
        $unit = ProductUnit::create([
            'product_id' => $product->id, 'unit_id' => Unit::create(['name' => 'وحدة' . uniqid(), 'symbol' => 'u', 'is_active' => true])->id,
            'conversion_factor' => 1, 'is_base_unit' => true, 'is_purchase_unit' => true, 'is_sale_unit' => true,
        ]);
        $warehouse = Warehouse::create(['name' => 'المستودع', 'code' => 'WH-' . uniqid(), 'is_active' => true]);

        $service = app(PurchaseIssueService::class);
        $issue = $service->create([
            'warehouse_id' => $warehouse->id, 'issue_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'quantity' => $quantity]],
        ], $this->adminUser->id);

        return $service->confirmIssue($issue, $this->adminUser->id);
    }
}
