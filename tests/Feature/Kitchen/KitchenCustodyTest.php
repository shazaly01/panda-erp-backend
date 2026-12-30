<?php

declare(strict_types=1);

namespace Tests\Feature\Kitchen;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\Reporting\IncomeStatementService;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Services\HandoverService;
use App\Modules\Kitchen\Services\KitchenSectionService;
use App\Modules\Kitchen\Services\SectionMovementService;
use App\Modules\Purchasing\Services\PurchaseIssueService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\PosTableService;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Illuminate\Validation\ValidationException;

/**
 * الصرف للقسم مصروف مرة واحدة، والمتابعة بعده كميات على الطباخين دون أي قيد
 */
class KitchenCustodyTest extends KitchenTestCase
{
    public function test_issue_to_section_is_deducted_from_stock_and_becomes_its_expense_once(): void
    {
        $issue = $this->issue(10);
        $this->handover($this->ahmed);
        $invoice = $this->sell(5);

        $this->assertSame($this->restaurant->id, $issue->cost_center_id);
        $this->assertSame('مواد خام الشاورما', $this->section->expenseAccount->name);
        $this->assertSame(1000.0, $this->expense());
        $this->assertSame(90.0, $this->warehouseStock($this->meat));

        // البيع إيراد فقط: لا تكلفة مبيعات ولا حركة مخزون للحم
        $this->assertSame('posted', $invoice->posting_status);
        $this->assertSame(0.0, $this->balance('sales_cogs'));
        $this->assertSame(-1000.0, $this->balance('inventory_asset'));
        $this->assertSame(0, StockMovement::where('reference_type', SalesInvoice::class)->count());

        // الربح = مبيعات 250 - مصروف 1000
        $profit = app(IncomeStatementService::class)->getIncomeStatement(now()->startOfYear()->toDateString(), now()->endOfYear()->toDateString(), false, $this->restaurant->id)['summary']['net_profit'];
        $this->assertSame(-750.0, round((float) $profit, 2));
    }

    public function test_ready_products_of_the_same_category_and_other_center_keep_the_normal_cost(): void
    {
        $this->handover($this->ahmed);
        $this->sell(3, $this->cola);

        $this->assertSame(15.0, $this->balance('sales_cogs'));
        $this->assertSame(47.0, $this->warehouseStock($this->cola));
        $this->assertDatabaseCount('kit_movements', 0);
    }

    public function test_two_cooks_full_day_matches_the_agreed_numbers(): void
    {
        $first = $this->handover($this->ahmed, [$this->meat->id => 2])['opened'];
        $this->issue(10);
        $this->sell(40);
        app(PosTableService::class)->assignOrAppendOrder($table = $this->table(), $this->order(2.5), $this->adminUser->id);
        app(SectionMovementService::class)->create($this->section, ['type' => 'waste', 'product_id' => $this->meat->id, 'quantity' => 0.3], $this->adminUser->id);

        $second = $this->handover($this->salim, [$this->meat->id => 3])['opened'];
        $ahmed = $this->line($first->id);
        $this->assertSame([2.0, 10.0, -8.5, -0.3, 3.2, 3.0, -0.2], [$ahmed['opening'], $ahmed['issue'], $ahmed['sale'], $ahmed['waste'], $ahmed['expected'], $ahmed['counted'], $ahmed['variance']]);

        $this->issue(5);
        $this->sell(30);
        $this->payTable($table->id);
        $this->handover(null, [$this->meat->id => 2.1]);

        $salim = $this->line($second->id);
        $this->assertSame([3.0, 5.0, -6.0, 2.0, 0.1], [$salim['opening'], $salim['issue'], $salim['sale'], $salim['expected'], $salim['variance']]);

        $report = collect($this->reports()->variance([])['cooks'])->keyBy('cook_name');
        $this->assertSame(-20.0, $report['أحمد']['shortage_value']);
        $this->assertSame(-0.2, $report['أحمد']['materials'][0]['variance']);
        $this->assertTrue($report['أحمد']['materials'][0]['over_tolerance']);
        $this->assertSame(10.0, $report['سالم']['surplus_value']);

        // المتابعة لم تضف أي قيد: صرفان وفاتورتان والطاولة فقط
        $this->assertSame(1500.0, $this->expense());
        $this->assertSame(0, JournalEntry::where('reference_type', KitchenMovement::class)->count());
    }

    public function test_table_order_is_charged_to_the_cook_at_order_time_and_removing_it_gives_back_to_him(): void
    {
        $table = $this->table();
        $first = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        app(PosTableService::class)->assignOrAppendOrder($table, $this->order(5), $this->adminUser->id);
        $second = $this->handover($this->salim, [$this->meat->id => 4])['opened'];
        app(PosTableService::class)->assignOrAppendOrder($table, $this->order(5), $this->adminUser->id);

        $this->assertSame(-1.0, $this->line($first->id)['sale']);
        $this->assertSame(-1.0, $this->line($second->id)['sale']);

        // إنقاص 7 وجبات: يُعكس آخر ما سُجّل أولاً (5 لسالم ثم 2 لأحمد)
        $draft = SalesInvoice::where('pos_table_id', $table->id)->firstOrFail();
        $item = $draft->items()->firstOrFail();
        app(SalesInvoiceService::class)->update($draft, ['items' => [
            ['id' => $item->id, 'product_id' => $item->product_id, 'unit_id' => $item->unit_id, 'quantity' => 3, 'unit_price' => 50],
        ]], $this->adminUser->id);

        $this->assertSame(0.0, $this->line($second->id)['sale'] + 0.0);
        $this->assertSame(-0.6, $this->line($first->id)['sale']);
    }

    public function test_editing_and_cancelling_an_old_invoice_corrects_its_own_cook(): void
    {
        $first = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        $invoice = $this->sell(10);
        $second = $this->handover($this->salim, [$this->meat->id => 3])['opened'];
        $item = $invoice->items->first();
        $edit = fn (float $quantity): SalesInvoice => app(SalesInvoiceService::class)->update($invoice->fresh(), ['items' => [
            ['id' => $item->id, 'product_id' => $item->product_id, 'unit_id' => $item->unit_id, 'quantity' => $quantity, 'unit_price' => 50],
        ]], $this->adminUser->id);

        $edit(15);
        $this->assertSame([-3.0, 1.0], [$this->line($first->id)['sale'], $this->line($first->id)['variance']]);

        // التعديل الثاني أيضاً على طباخ وقت البيع لا على المستلم الآن
        $this->travel(5)->minutes();
        $edit(20);
        $this->assertSame([-4.0, 0.0], [$this->line($first->id)['sale'], $this->line($second->id)['sale']]);

        app(SalesInvoiceService::class)->cancel($invoice->fresh(), $this->adminUser->id);
        $this->assertSame([0.0, -2.0], [$this->line($first->id)['sale'] + 0.0, $this->line($first->id)['variance']]);

        // سالم لم يتأثر
        $this->assertSame([3.0, 0.0], [$this->line($second->id)['opening'], $this->line($second->id)['sale']]);
    }

    public function test_invoice_sold_before_the_section_existed_keeps_its_old_system_when_edited(): void
    {
        $dish = $this->product('بيتزا', Product::TYPE_COMPOSITE, Product::POLICY_AUTO_DEDUCT_BOM, 0, $this->piece, null);
        $dish->update(['category_id' => null]);
        $this->recipe($dish, [[$this->meat, 0.1]]);
        $invoice = $this->sell(10, $dish);
        $this->assertSame(99.0, $this->warehouseStock($this->meat));

        $this->travel(5)->minutes();
        app(KitchenSectionService::class)->update($this->section, ['sell_product_ids' => [$dish->id]], $this->adminUser->id);
        $item = $invoice->items->first();
        app(SalesInvoiceService::class)->update($invoice->fresh(), ['items' => [
            ['id' => $item->id, 'product_id' => $dish->id, 'unit_id' => $item->unit_id, 'quantity' => 20, 'unit_price' => 50],
        ]], $this->adminUser->id);

        $this->assertSame(98.0, $this->warehouseStock($this->meat));
        $this->assertDatabaseCount('kit_movements', 0);
    }

    public function test_recipe_change_does_not_touch_past_consumption(): void
    {
        $shift = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        $invoice = $this->sell(10);
        $this->shawarma->boms()->first()->items()->update(['quantity' => 0.3]);
        $this->sell(10);

        $this->assertSame(-5.0, $this->line($shift->id)['sale']);

        app(SalesInvoiceService::class)->cancel($invoice->fresh(), $this->adminUser->id);
        $this->assertSame(-3.0, $this->line($shift->id)['sale']);
    }

    public function test_material_left_uncounted_carries_over_and_its_variance_is_shared(): void
    {
        $bread = $this->product('خبز', Product::TYPE_RAW_MATERIAL, Product::POLICY_DIRECT_DEDUCTION, 10, $this->piece);
        $this->stock($bread, 100);
        $this->shawarma->boms()->first()->items()->create(['raw_material_id' => $bread->id, 'product_unit_id' => $bread->units()->value('id'), 'quantity' => 1, 'waste_percentage' => 0]);

        $first = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        $this->issue(50, $bread);
        $invoice = $this->sell(10);
        $second = $this->handover($this->salim, [$this->meat->id => 3])['opened'];

        $this->assertNull($this->line($first->id, $bread)['variance']);
        $this->assertSame([40.0, true], [$this->line($second->id, $bread)['opening'], $this->line($second->id, $bread)['is_shared']]);

        // تصحيح فاتورة أحمد بعد التسليم يصل إلى استلام سالم لأن الخبز لم يُجرد بينهما
        app(SalesInvoiceService::class)->cancel($invoice->fresh(), $this->adminUser->id);
        $this->assertSame([50.0, 3.0], [$this->line($second->id, $bread)['opening'], $this->line($second->id)['opening']]);

        $this->handover($this->salim, [$this->meat->id => 3, $bread->id => 48]);
        $salim = collect($this->reports()->variance(['cook_id' => $this->salim->id])['cooks'][0]['materials'])->keyBy('product_name');
        $this->assertSame([0.0, -2.0, -20.0], [$salim['خبز']['variance'], $salim['خبز']['shared_variance'], $salim['خبز']['shared_value']]);
    }

    public function test_sales_without_a_cook_attach_to_the_next_one_without_affecting_his_result(): void
    {
        $this->handover($this->ahmed, [$this->meat->id => 5]);
        $this->handover(null, [$this->meat->id => 5]);
        $this->sell(5);
        $this->assertSame(4.0, $this->remaining());

        // استلم بجرد: وجد 3.5، والنصف الناقص حدث في فترة بلا طباخ
        $shift = $this->handover($this->salim, [$this->meat->id => 3.5])['opened'];
        $line = $this->line($shift->id);
        $this->assertSame([3.5, -0.5], [$line['expected'], $line['gap']]);

        $alerts = collect($this->reports()->alerts([]))->pluck('type');
        $this->assertTrue($alerts->contains('unattended_sales'));
    }

    public function test_correcting_the_last_count_moves_the_next_opening(): void
    {
        $first = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        $second = $this->handover($this->salim, [$this->meat->id => 4])['opened'];

        app(HandoverService::class)->correct($first->fresh(), [['product_id' => $this->meat->id, 'quantity' => 4.8]]);
        $this->assertSame([-0.2, 4.8], [$this->line($first->id)['variance'], $this->line($second->id)['opening']]);

        $this->handover($this->ahmed, [$this->meat->id => 4.8]);
        $this->expectException(ValidationException::class);
        app(HandoverService::class)->correct($first->fresh(), [['product_id' => $this->meat->id, 'quantity' => 4]]);
    }

    public function test_important_material_must_be_counted(): void
    {
        app(KitchenSectionService::class)->update($this->section, ['count_items' => [['product_id' => $this->meat->id]]], $this->adminUser->id);
        $this->handover($this->ahmed);
        $this->issue(5);

        try {
            $this->handover($this->salim);
            $this->fail('كان يجب طلب جرد اللحم.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('لحم', $e->errors()['counts'][0]);
        }

        // الرفض لم يغيّر شيئاً، والصفر جرد صحيح
        $this->assertSame($this->ahmed->id, $this->section->openShift()->first()->cook_id);
        $this->handover($this->salim, [$this->meat->id => 0]);
        $this->assertSame(0.0, $this->remaining());
    }

    public function test_editing_moving_and_cancelling_an_issue_follow_the_original_receiver(): void
    {
        $service = app(PurchaseIssueService::class);
        $first = $this->handover($this->ahmed, [$this->meat->id => 0])['opened'];
        $issue = $this->issue(10);
        $this->handover($this->salim, [$this->meat->id => 10]);
        $item = $issue->items->first();

        $issue = $service->update($issue, ['items' => [
            ['id' => $item->id, 'product_id' => $item->product_id, 'product_unit_id' => $item->product_unit_id, 'quantity' => 12, 'unit_cost' => 100],
        ]], $this->adminUser->id);
        $this->assertSame([12.0, -2.0], [$this->line($first->id)['issue'], $this->line($first->id)['variance']]);
        $this->assertSame([1200.0, 88.0], [$this->expense(), $this->warehouseStock($this->meat)]);

        $pizza = app(KitchenSectionService::class)->create(['name' => 'البيتزا', 'cost_center_id' => $this->restaurant->id], $this->adminUser->id);
        $issue = $service->update($issue, ['kitchen_section_id' => $pizza->id], $this->adminUser->id);
        $this->assertSame([0.0, 0.0], [$this->line($first->id)['issue'], $this->expense()]);
        $this->assertSame(1200.0, round((float) $pizza->expenseAccount->getCurrentBalance(), 2));

        $service->cancelIssue($issue, $this->adminUser->id);
        $this->assertSame(0.0, round((float) $pizza->expenseAccount->getCurrentBalance(), 2));
        $this->assertSame(0.0, (float) KitchenMovement::where('section_id', $pizza->id)->sum('quantity'));
        $this->assertSame(100.0, $this->warehouseStock($this->meat));
    }

    public function test_issue_above_warehouse_stock_is_refused(): void
    {
        $this->assertThrows(fn () => $this->issue(101), ValidationException::class);

        $this->assertSame(100.0, $this->warehouseStock($this->meat));
        $this->assertDatabaseCount('kit_movements', 0);
    }

    public function test_returned_meal_refunds_only(): void
    {
        $shift = $this->handover($this->ahmed, [$this->meat->id => 5])['opened'];
        $invoice = $this->sell(10);
        $service = app(SalesReturnService::class);
        $return = $service->create([
            'sales_invoice_id' => $invoice->id, 'partner_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [[
                'sales_invoice_item_id' => $invoice->items->first()->id, 'product_id' => $this->shawarma->id,
                'unit_id' => $this->piece->id, 'quantity' => 2, 'unit_price' => 50, 'item_condition' => 'good',
            ]],
        ], $this->adminUser->id);
        $service->post($service->confirm($return, $this->adminUser->id), $this->adminUser->id);

        $this->assertSame(0, StockMovement::where('reference_type', SalesReturn::class)->count());
        $this->assertSame(0.0, $this->balance('sales_cogs'));
        $this->assertSame(-2.0, $this->line($shift->id)['sale']);
        $this->assertSame(400.0, $this->reports()->sectionCosts([])['totals']['sales']);
    }

    public function test_returning_material_to_the_warehouse_reduces_the_expense(): void
    {
        $this->handover($this->ahmed);
        $this->issue(10);
        app(SectionMovementService::class)->create($this->section, [
            'type' => 'return', 'product_id' => $this->meat->id, 'quantity' => 4, 'warehouse_id' => $this->warehouse->id,
        ], $this->adminUser->id);

        $this->assertSame([600.0, 94.0, 6.0], [$this->expense(), $this->warehouseStock($this->meat), $this->remaining()]);
        $this->assertSame(-600.0, $this->balance('inventory_asset'));
        $this->assertSame(600.0, $this->reports()->sectionCosts([])['totals']['expense']);
    }

    public function test_hospitality_meal_is_split_to_its_materials_and_deleted_as_one(): void
    {
        $this->handover($this->ahmed, [$this->meat->id => 5]);
        $service = app(SectionMovementService::class);
        $movement = $service->create($this->section, ['type' => 'hospitality', 'product_id' => $this->shawarma->id, 'quantity' => 2, 'notes' => 'ضيف'], $this->adminUser->id);

        $this->assertSame(4.6, $this->remaining());
        $row = $this->reports()->losses([])['rows'][0];
        $this->assertSame(['شاورما', 2.0, 40.0, true], [$row['product_name'], $row['quantity'], $row['value'], $row['can_delete']]);

        $service->delete($movement->fresh());
        $this->assertSame(5.0, $this->remaining());
    }

    public function test_dish_sold_from_another_center_is_deducted_from_its_section_with_an_alert(): void
    {
        $this->handover($this->ahmed, [$this->meat->id => 5]);
        $this->posShift->terminal->update(['cost_center_id' => $this->market->id]);
        $this->sell(5);

        $this->assertSame(4.0, $this->remaining());
        $this->assertTrue(collect($this->reports()->alerts([]))->pluck('type')->contains('cross_center_sales'));
    }

    public function test_same_category_in_two_restaurants_goes_to_the_selling_restaurant(): void
    {
        $other = app(KitchenSectionService::class)->create([
            'name' => 'شاورما السوبرماركت', 'cost_center_id' => $this->market->id, 'sell_category_ids' => [$this->shawarmaCategory->id],
        ], $this->adminUser->id);
        $this->posShift->terminal->update(['cost_center_id' => $this->market->id]);

        $this->assertSame($other->id, $this->sell(1)->items->first()->kitchen_section_id);
    }

    public function test_disabled_module_leaves_sales_on_the_warehouse_recipe(): void
    {
        config(['kitchen.enabled' => false]);
        $this->sell(10);

        $this->assertSame(98.0, $this->warehouseStock($this->meat));
        $this->assertSame(200.0, $this->balance('sales_cogs'));
        $this->assertDatabaseCount('kit_movements', 0);
    }

    public function test_quantities_report_groups_by_cook_and_section(): void
    {
        $this->handover($this->ahmed);
        $this->issue(10);
        $this->handover($this->salim, [$this->meat->id => 10]);
        $this->issue(4);
        $this->sell(5);

        $byCook = collect($this->reports()->quantities([])['groups'])->keyBy('cook_name');
        $this->assertSame([10.0, 4.0, 1.0], [$byCook['أحمد']['materials'][0]['issued'], $byCook['سالم']['materials'][0]['issued'], $byCook['سالم']['materials'][0]['consumed']]);
        $this->assertSame(14.0, $this->reports()->quantities([], 'section')['groups'][0]['materials'][0]['issued']);
        $this->assertSame([], $this->reports()->quantities(['date_to' => now()->subDays(2)->toDateString()])['groups']);
    }

    protected function order(float $quantity): array
    {
        return ['shift_id' => $this->posShift->id, 'items' => [
            ['product_id' => $this->shawarma->id, 'unit_id' => $this->piece->id, 'quantity' => $quantity, 'unit_price' => 50],
        ]];
    }

    protected function payTable(int $tableId): void
    {
        $draft = SalesInvoice::where('pos_table_id', $tableId)->where('status', 'draft')->firstOrFail();
        app(SalesInvoiceService::class)->update($draft, ['auto_post' => true, 'shift_id' => $this->posShift->id], $this->adminUser->id);
    }
}
