<?php

declare(strict_types=1);

namespace Tests\Feature\Kitchen;

use App\Models\User;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Kitchen\Services\KitchenSectionService;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

class KitchenApiTest extends KitchenTestCase
{
    public function test_module_is_hidden_and_closed_when_disabled(): void
    {
        $this->getJson('/api/kitchen/sections')->assertOk();
        config(['kitchen.enabled' => false]);

        $this->getJson('/api/kitchen/sections')->assertNotFound()->assertJsonPath('code', 'kitchen_disabled');
    }

    public function test_section_is_created_with_its_own_account_and_a_category_belongs_to_one_section(): void
    {
        $this->postJson('/api/kitchen/sections', ['name' => 'البيتزا', 'cost_center_id' => $this->restaurant->id])
            ->assertCreated()
            ->assertJsonPath('data.expense_account.name', 'مواد خام البيتزا');

        $this->postJson('/api/kitchen/sections', [
            'name' => 'مكرر', 'cost_center_id' => $this->restaurant->id, 'sell_category_ids' => [$this->shawarmaCategory->parent_id],
        ])->assertUnprocessable()->assertJsonValidationErrors('sell_category_ids');
    }

    public function test_used_section_is_not_deleted_and_working_section_is_not_stopped(): void
    {
        $this->handover($this->ahmed);

        $this->deleteJson("/api/kitchen/sections/{$this->section->id}")->assertUnprocessable();
        $this->putJson("/api/kitchen/sections/{$this->section->id}", ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    }

    public function test_handover_in_kitchen_unit_and_expected_is_hidden_until_allowed(): void
    {
        $box = ProductUnit::create([
            'product_id' => $this->meat->id, 'unit_id' => Unit::create(['name' => 'كرتون', 'symbol' => 'bx', 'is_active' => true])->id,
            'conversion_factor' => 5, 'is_base_unit' => false, 'is_purchase_unit' => true, 'is_sale_unit' => false,
        ]);
        app(KitchenSectionService::class)->update($this->section, ['count_items' => [['product_id' => $this->meat->id, 'product_unit_id' => $box->id]]], $this->adminUser->id);
        $url = "/api/kitchen/sections/{$this->section->id}";

        $this->postJson("{$url}/handover", ['cook_id' => $this->ahmed->id, 'counts' => [['product_id' => $this->meat->id, 'product_unit_id' => $box->id, 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('message', 'تم الاستلام.')->assertJsonPath('data', null);
        $this->assertSame(10.0, $this->remaining());

        $this->getJson("{$url}/count-sheet")->assertOk()
            ->assertJsonPath('data.0.product_name', 'لحم')->assertJsonPath('data.0.is_required', true)
            ->assertJsonPath('data.0.unit_id', $box->id)->assertJsonPath('data.0.expected', null);

        app(KitchenSectionService::class)->update($this->section->fresh(), ['show_expected' => true], $this->adminUser->id);
        $this->getJson("{$url}/count-sheet")->assertJsonPath('data.0.expected', 2);

        $this->travel(1)->minutes();
        $this->postJson("{$url}/handover", ['cook_id' => $this->salim->id, 'counts' => [['product_id' => $this->meat->id, 'product_unit_id' => $box->id, 'quantity' => 1.8]]])
            ->assertCreated()->assertJsonPath('message', 'تم التسليم.')->assertJsonPath('data.lines.0.variance', -0.2)->assertJsonPath('data.lines.0.variance_value', -100);

        $this->getJson('/api/kitchen/sections')->assertOk()
            ->assertJsonPath('data.0.open_shift.cook.name', 'سالم')->assertJsonPath('data.0.stock.0.quantity', 1.8)->assertJsonPath('data.0.last_shift.variance_value', -100);

        // وحدة مادة أخرى مرفوضة
        $this->postJson("{$url}/handover", ['cook_id' => $this->ahmed->id, 'counts' => [
            ['product_id' => $this->meat->id, 'product_unit_id' => $this->cola->units()->value('id'), 'quantity' => 1],
        ]])->assertUnprocessable();
    }

    public function test_supervisor_hands_over_without_seeing_results(): void
    {
        $role = Role::create(['name' => 'مشرف مطبخ', 'guard_name' => 'api']);
        $role->givePermissionTo(['kitchen.sections.view', 'kitchen.shifts.handover']);
        $supervisor = User::factory()->create();
        $supervisor->assignRole($role);
        $this->handover($this->ahmed, [$this->meat->id => 5]);
        Sanctum::actingAs($supervisor);

        $this->getJson('/api/kitchen/sections')->assertOk()->assertJsonPath('data.0.stock', null)->assertJsonPath('data.0.last_shift', null);
        $this->postJson("/api/kitchen/sections/{$this->section->id}/handover", ['cook_id' => $this->salim->id, 'counts' => [['product_id' => $this->meat->id, 'quantity' => 4]]])
            ->assertCreated()->assertJsonPath('data', null);
        $this->getJson('/api/kitchen/reports/variance')->assertForbidden();
        $this->postJson('/api/kitchen/cooks', ['name' => 'جديد'])->assertForbidden();
    }

    public function test_issue_from_the_existing_screen_with_a_section_and_repeating_the_last_one(): void
    {
        $id = $this->postJson('/api/purchasing/issues', [
            'warehouse_id' => $this->warehouse->id, 'kitchen_section_id' => $this->section->id, 'issue_date' => now()->toDateString(),
            'items' => [['product_id' => $this->meat->id, 'product_unit_id' => $this->meat->units()->value('id'), 'quantity' => 3]],
        ])->assertCreated()->assertJsonPath('data.kitchen_section.name', 'الشاورما')->assertJsonPath('data.cost_center_id', $this->restaurant->id)->json('data.id');

        $this->getJson("/api/kitchen/sections/{$this->section->id}/last-issue")->assertOk()->assertJsonPath('data', null);
        $this->postJson("/api/purchasing/issues/{$id}/confirm")->assertOk();
        $this->getJson("/api/kitchen/sections/{$this->section->id}/last-issue")->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson('/api/kitchen/sections/options')->assertOk()->assertJsonPath('data.0.name', 'الشاورما');
        $this->assertSame(3.0, $this->remaining());
    }

    public function test_cashier_sees_kitchen_dishes_always_available(): void
    {
        $products = collect($this->getJson("/api/sales/terminals/{$this->posShift->pos_terminal_id}/catalog")->assertOk()->json('data.products'))->keyBy('id');

        $this->assertSame(['no_stock_deduction', null], [$products[$this->shawarma->id]['effective_inventory_policy'], $products[$this->shawarma->id]['available_quantity']]);
        $this->assertEquals(50, $products[$this->cola->id]['available_quantity']);
    }

    public function test_section_lists_its_active_dishes_only(): void
    {
        $this->cola->update(['is_active' => false]);

        $this->getJson("/api/kitchen/sections/{$this->section->id}/dishes")->assertOk()
            ->assertJsonPath('data.0.product_name', 'شاورما')
            ->assertJsonMissing(['product_id' => $this->cola->id])
            ->assertJsonMissing(['product_id' => $this->meat->id]);
    }

    public function test_cooks_and_reports_endpoints(): void
    {
        $cookId = $this->postJson('/api/kitchen/cooks', ['name' => 'خالد', 'section_id' => $this->section->id])->assertCreated()->json('data.id');
        $this->putJson("/api/kitchen/cooks/{$cookId}", ['section_id' => null])->assertOk()->assertJsonPath('data.section', null);
        $this->deleteJson("/api/kitchen/cooks/{$cookId}")->assertOk();

        $this->handover($this->ahmed);
        $this->issue(10);
        $this->sell(5);
        $this->postJson("/api/kitchen/sections/{$this->section->id}/movements", ['type' => 'waste', 'product_id' => $this->meat->id, 'quantity' => 1])->assertCreated();
        $this->postJson("/api/kitchen/sections/{$this->section->id}/movements", ['type' => 'return', 'product_id' => $this->meat->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        $shiftId = $this->handover($this->salim, [$this->meat->id => 8])['closed']->id;

        $this->deleteJson("/api/kitchen/cooks/{$this->ahmed->id}")->assertUnprocessable();
        $this->getJson("/api/kitchen/shifts/{$shiftId}")->assertOk()->assertJsonPath('data.lines.0.expected', 8)->assertJsonPath('data.shift.cook.name', 'أحمد');
        $this->putJson("/api/kitchen/shifts/{$shiftId}/counts", ['counts' => [['product_id' => $this->meat->id, 'quantity' => 7]]])->assertOk()->assertJsonPath('data.lines.0.variance', -1);
        $this->getJson('/api/kitchen/shifts?cook_id=' . $this->ahmed->id)->assertOk()->assertJsonCount(1, 'data');

        $range = '?date_from=' . now()->toDateString() . '&date_to=' . now()->toDateString();
        $this->getJson("/api/kitchen/reports/quantities{$range}")->assertOk()->assertJsonPath('data.total_issued_value', 1000);
        $this->getJson("/api/kitchen/reports/variance{$range}")->assertOk()->assertJsonPath('data.shortage_value', -100);
        $this->getJson("/api/kitchen/reports/section-costs{$range}")->assertOk()
            ->assertJsonPath('data.sections.0.expense', 1000)->assertJsonPath('data.sections.0.sales', 250)->assertJsonPath('data.sections.0.remaining_value', 700);
        $this->getJson("/api/kitchen/reports/losses{$range}")->assertOk()->assertJsonPath('data.totals.waste', 100);
        $this->getJson("/api/kitchen/reports/alerts{$range}")->assertOk();
    }
}
