<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Models\Adjustment;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\StockMovementService;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\ApiTestCase;

/**
 * كرت الصنف وتقرير المطابقة يقرآن كل أنواع الحركات بالوحدة الأساسية، فيطابقان الرصيد الفعلي
 */
class StockReportsTest extends ApiTestCase
{
    private Warehouse $main;
    private Warehouse $branch;
    private Product $product;
    private ProductUnit $piece;
    private ProductUnit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        foreach (['stock_card', 'integrity_audit'] as $report) {
            $this->adminUser->givePermissionTo(Permission::findOrCreate("inventory.reports.{$report}", 'api'));
        }

        $this->main = Warehouse::create(['name' => 'الرئيسي', 'code' => 'WH-1', 'is_active' => true]);
        $this->branch = Warehouse::create(['name' => 'الفرع', 'code' => 'WH-2', 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'كولا', 'sku' => 'SKU-1', 'type' => 'storable', 'inventory_policy' => 'standard',
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => 10, 'is_active' => true,
        ]);
        $this->piece = $this->unit('حبة', 1, true);
        $this->carton = $this->unit('كرتونة', 12, false);
    }

    public function test_every_movement_type_is_counted_in_the_base_unit(): void
    {
        $this->everyMovement();

        $card = $this->card();

        $this->assertEquals(100 + 24 + 4 + 5 + 6 + 7, $card['summary']['total_in_quantity']);
        $this->assertEquals(12 + 3 + 2 + 1 + 4 + 5 + 6 + 7, $card['summary']['total_out_quantity']);
        $this->assertEquals($this->stock(), $card['summary']['closing_balance']);
        $this->assertSame('حبة', $card['product']['base_unit']);
        $this->assertSame([], array_values(array_filter($card['movements'], fn (array $row): bool => ! $row['is_balance_aligned'])));

        $purchase = collect($card['movements'])->firstWhere('movement_type', 'purchase');
        $this->assertSame(['in', 'استلام مشتريات', 'كرتونة'], [$purchase['direction'], $purchase['movement_type_label'], $purchase['unit']]);
        $this->assertEquals([24, 2, 10, 120, 240], [
            $purchase['in_quantity'], $purchase['movement_quantity'], $purchase['unit_cost'], $purchase['movement_unit_cost'], $purchase['total_cost'],
        ]);

        $audit = $this->audit();
        $this->assertSame('HEALTHY', $audit['audit_status']);
        $this->assertSame(1, $audit['summary']['total_matched_positions']);
    }

    public function test_card_of_all_warehouses_compares_each_movement_with_its_own_warehouse(): void
    {
        $this->move('opening_balance', 50);
        $this->move('opening_balance', 20, warehouse: $this->branch);
        $this->travel(2)->days();
        $this->move('transfer_out', 10);
        $this->move('transfer_in', 10, warehouse: $this->branch);

        $card = $this->card(['start_date' => now()->toDateString()]);
        $this->assertEquals([70, 70], [$card['summary']['opening_balance'], $card['summary']['closing_balance']]);
        $this->assertSame([true, true], array_column($card['movements'], 'is_balance_aligned'));

        $branch = $this->card(['warehouse_id' => $this->branch->id]);
        $this->assertEquals(30, $branch['summary']['closing_balance']);
    }

    public function test_removing_a_document_keeps_later_movements_aligned(): void
    {
        $document = $this->document();
        $this->move('opening_balance', 50);
        $this->move('adjustment_in', 1, $this->carton, reference: $document);
        $this->assertSame('ADJ-1', $this->card()['movements'][1]['reference']['document_number']);
        $this->move('sales', 5);

        app(StockMovementService::class)->clearDocumentMovements($document);

        $card = $this->card();
        $this->assertEquals([45, 45], [$this->stock(), $card['summary']['closing_balance']]);
        $this->assertSame([true, true], array_column($card['movements'], 'is_balance_aligned'));
        $this->assertSame('HEALTHY', $this->audit()['audit_status']);
    }

    public function test_changing_or_removing_the_unit_later_does_not_change_the_history(): void
    {
        $document = $this->document();
        $this->move('purchase', 2, $this->carton, reference: $document);
        $this->move('sales', 1 / 3, $this->carton);
        $this->carton->update(['conversion_factor' => 24]);
        $this->carton->delete();

        $card = $this->card();
        $this->assertEquals([20, 20], [$this->stock(), $card['summary']['closing_balance']]);
        $this->assertSame('كرتونة', $card['movements'][0]['unit']);
        $this->assertSame('HEALTHY', $this->audit()['audit_status']);

        app(StockMovementService::class)->clearDocumentMovements($document);
        $this->assertEquals(-4, $this->stock());
    }

    public function test_audit_still_reports_a_real_difference(): void
    {
        $this->move('purchase', 2, $this->carton);
        ProductStock::where('product_id', $this->product->id)->update(['quantity' => 20]);

        $audit = $this->audit();

        $this->assertSame('DISCREPANCIES_FOUND', $audit['audit_status']);
        $this->assertCount(1, $audit['discrepancies']);
        $this->assertSame('الرئيسي', $audit['discrepancies'][0]['warehouse_name']);
        $this->assertEquals([20, 24, -4], [
            $audit['discrepancies'][0]['stock_table_quantity'], $audit['discrepancies'][0]['movements_calculated_quantity'], $audit['discrepancies'][0]['difference'],
        ]);
    }

    public function test_migration_fills_the_base_quantity_of_old_movements(): void
    {
        $movement = $this->move('purchase', 2, $this->carton);
        StockMovement::query()->update(['base_quantity' => 0]);
        $migration = require base_path('app/Modules/Inventory/Database/Migrations/2026_12_30_063639_add_base_quantity_to_inventory_stock_movements_table.php');

        // العمود موجود، وإضافته هنا تنهي معاملة الاختبار، فيُختبر ملء القيم وحده
        Schema::shouldReceive('table')->once();
        $migration->up();

        $this->assertEquals(24, $movement->fresh()->base_quantity);
    }

    private function everyMovement(): void
    {
        $this->move('opening_balance', 100);
        $this->move('purchase', 2, $this->carton, cost: 120);
        $this->move('sales', 1, $this->carton, cost: 120);
        $this->move('purchase_return', 3);
        $this->move('damage', 2);
        $this->move('loss', 1);
        foreach (['', 'transfer_', 'adjustment_', 'production_'] as $index => $prefix) {
            $this->move("{$prefix}in", 4 + $index);
            $this->move("{$prefix}out", 4 + $index);
        }
        $this->assertSame(
            collect([...StockMovement::INFLOW_TYPES, ...StockMovement::OUTFLOW_TYPES])->sort()->values()->all(),
            StockMovement::query()->distinct()->pluck('movement_type')->sort()->values()->all()
        );
    }

    private function move(string $type, float $quantity, ?ProductUnit $unit = null, float $cost = 10, ?Warehouse $warehouse = null, ?Adjustment $reference = null): StockMovement
    {
        return app(StockMovementService::class)->recordMovement(
            productId: $this->product->id,
            warehouseId: ($warehouse ?? $this->main)->id,
            productUnitId: ($unit ?? $this->piece)->id,
            movementType: $type,
            quantity: $quantity,
            unitCost: $cost,
            reference: $reference,
            userId: $this->adminUser->id
        );
    }

    private function document(): Adjustment
    {
        return Adjustment::create([
            'adjustment_number' => 'ADJ-1', 'warehouse_id' => $this->main->id, 'type' => 'opening_balance', 'status' => 'draft',
            'adjustment_date' => now()->toDateString(), 'created_by' => $this->adminUser->id,
        ]);
    }

    private function unit(string $name, float $factor, bool $base): ProductUnit
    {
        return ProductUnit::create([
            'product_id' => $this->product->id, 'unit_id' => Unit::create(['name' => $name, 'symbol' => $name, 'is_active' => true])->id,
            'conversion_factor' => $factor, 'is_base_unit' => $base, 'is_purchase_unit' => ! $base, 'is_sale_unit' => $base,
        ]);
    }

    private function stock(): float
    {
        return (float) ProductStock::where('product_id', $this->product->id)->sum('quantity');
    }

    private function card(array $filters = []): array
    {
        return $this->getJson('/api/inventory/reports/stock-card?' . http_build_query(['product_id' => $this->product->id] + $filters))->assertOk()->json('data');
    }

    private function audit(): array
    {
        return $this->getJson('/api/inventory/reports/integrity-audit')->assertOk()->json('data');
    }
}
