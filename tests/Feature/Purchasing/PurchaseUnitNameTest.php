<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Purchasing\Http\Resources\PurchaseBillItemResource;
use App\Modules\Purchasing\Http\Resources\PurchaseBillResource;
use App\Modules\Purchasing\Http\Resources\PurchaseOrderItemResource;
use App\Modules\Purchasing\Http\Resources\PurchaseReceiptItemResource;
use App\Modules\Purchasing\Http\Resources\PurchaseRequisitionItemResource;
use App\Modules\Purchasing\Http\Resources\PurchaseReturnItemResource;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Purchasing\Models\PurchaseBillItem;
use App\Modules\Purchasing\Models\PurchaseOrderItem;
use App\Modules\Purchasing\Models\PurchaseReceiptItem;
use App\Modules\Purchasing\Models\PurchaseRequisitionItem;
use App\Modules\Purchasing\Models\PurchaseReturnItem;
use Tests\ApiTestCase;

/**
 * اسم الوحدة يصل مع بنود مستندات الشراء، وعليه تعتمد أوراقها المطبوعة
 */
class PurchaseUnitNameTest extends ApiTestCase
{
    public function test_every_purchasing_document_line_carries_its_unit_name(): void
    {
        $product = Product::create([
            'name' => 'صنف', 'sku' => 'SKU-1', 'type' => 'storable', 'inventory_policy' => 'standard',
            'tracking_type' => 'none', 'valuation_method' => 'avco', 'cost_price' => 100, 'is_active' => true,
        ]);
        $unit = ProductUnit::create([
            'product_id' => $product->id, 'unit_id' => Unit::create(['name' => 'كرتونة', 'symbol' => 'k', 'is_active' => true])->id,
            'conversion_factor' => 1, 'is_base_unit' => true, 'is_purchase_unit' => true, 'is_sale_unit' => true,
        ]);

        foreach ([
            PurchaseRequisitionItemResource::class => new PurchaseRequisitionItem(),
            PurchaseOrderItemResource::class       => new PurchaseOrderItem(),
            PurchaseReceiptItemResource::class     => new PurchaseReceiptItem(),
            PurchaseBillItemResource::class        => new PurchaseBillItem(),
            PurchaseReturnItemResource::class      => new PurchaseReturnItem(),
        ] as $resource => $item) {
            $item->setRelation('productUnit', $unit);
            $this->assertSame('كرتونة', $resource::make($item)->resolve()['product_unit']['name'], $resource);
        }

        $bill = (new PurchaseBill(['status' => 'draft']))->setRelation('items', collect([(new PurchaseBillItem())->setRelation('productUnit', $unit)]));
        $this->assertSame('كرتونة', PurchaseBillResource::make($bill)->resolve()['items'][0]['product_unit']['name']);
    }
}
