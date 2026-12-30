<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Services\Reports;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * كل كميات الكرت بالوحدة الأساسية للصنف، والكمية كما أُدخلت في المستند تأتي معها في movement_quantity.
 */
class ItemStockCardReportService
{
    /**
     * @var array<string, string>
     */
    protected const REFERENCE_LABELS = [
        'SalesInvoice'    => 'فاتورة مبيعات',
        'SalesReturn'     => 'مرتجع مبيعات',
        'PurchaseBill'    => 'فاتورة مشتريات',
        'PurchaseReceipt' => 'إذن استلام',
        'PurchaseReturn'  => 'مرتجع مشتريات',
        'PurchaseIssue'   => 'إذن صرف',
        'Adjustment'      => 'تسوية',
        'Transfer'        => 'تحويل',
        'ProductionOrder' => 'أمر إنتاج',
        'StockSerial'     => 'رقم تسلسلي',
        'Custody'         => 'عهدة',
        'KitchenMovement' => 'حركة مطبخ',
    ];

    /**
     * @var list<string>
     */
    protected const DOCUMENT_NUMBER_COLUMNS = [
        'transfer_number',
        'adjustment_number',
        'order_number',
        'invoice_number',
        'bill_number',
        'receipt_number',
        'return_number',
        'issue_number',
        'serial_number',
        'code',
    ];

    /**
     * توليد تقرير كارت الصنف التفصيلي والرصيد التراكمي
     */
    public function generate(array $filters): array
    {
        $productId = (int) ($filters['product_id'] ?? 0);
        $warehouseId = isset($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        $startDate = !empty($filters['start_date']) ? Carbon::parse($filters['start_date'])->startOfDay() : null;
        $endDate = !empty($filters['end_date']) ? Carbon::parse($filters['end_date'])->endOfDay() : null;

        $product = Product::with(['category', 'units.unit'])->findOrFail($productId);

        // 1. حساب الرصيد الافتتاحي قبل تاريخ البدء المحدد، ولكل رصيد (مخزن/موقع/تشغيلة) على حدة
        $openingBalance = 0.0000;
        $openingCost = 0.0000;
        $positionBalances = [];

        if ($startDate !== null) {
            $priorTotals = StockMovement::query()
                ->where('product_id', $productId)
                ->where('created_at', '<', $startDate)
                ->when($warehouseId !== null, fn (Builder $q) => $q->where('warehouse_id', $warehouseId))
                ->selectRaw('warehouse_id, location_id, batch_id, movement_type, SUM(base_quantity) as total_quantity, SUM(total_cost) as total_cost')
                ->groupBy(['warehouse_id', 'location_id', 'batch_id', 'movement_type'])
                ->get();

            foreach ($priorTotals as $prior) {
                $sign = $this->direction($prior->movement_type);
                $position = $this->positionKey($prior);

                $openingBalance += $sign * (float) $prior->total_quantity;
                $openingCost += $sign * (float) $prior->total_cost;
                $positionBalances[$position] = ($positionBalances[$position] ?? 0.0) + $sign * (float) $prior->total_quantity;
            }

            $openingBalance = round($openingBalance, 4);
            $openingCost = round($openingCost, 4);
        }

        // 2. جلب حركات الصنف خلال الفترة
        $movements = StockMovement::query()
            ->with([
                'warehouse',
                'location',
                'productUnit.unit',
                'batch',
                'serial',
                'creator',
                'reference',
            ])
            ->where('product_id', $productId)
            ->when($warehouseId !== null, fn (Builder $q) => $q->where('warehouse_id', $warehouseId))
            ->when($startDate !== null, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->when($endDate !== null, fn (Builder $q) => $q->where('created_at', '<=', $endDate))
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $runningBalance = $openingBalance;
        $totalInQty = 0.0000;
        $totalOutQty = 0.0000;
        $totalInCost = 0.0000;
        $totalOutCost = 0.0000;

        $detailedMovements = [];

        foreach ($movements as $movement) {
            $qty = (float) $movement->base_quantity;
            $totalCost = (float) $movement->total_cost;
            $sign = $this->direction($movement->movement_type);

            if ($sign > 0) {
                $totalInQty += $qty;
                $totalInCost += $totalCost;
            } elseif ($sign < 0) {
                $totalOutQty += $qty;
                $totalOutCost += $totalCost;
            }

            $runningBalance = round($runningBalance + $sign * $qty, 4);

            // الرصيد المسجل مع الحركة يخص مخزنها وموقعها وتشغيلتها، فيُقارن برصيدها لا بإجمالي الصنف
            $position = $this->positionKey($movement);
            $positionBalances[$position] = round(($positionBalances[$position] ?? 0.0) + $sign * $qty, 4);
            $recordedBalance = (float) $movement->balance_after_movement;

            $referenceDetails = null;
            if ($movement->reference) {
                $referenceType = class_basename($movement->reference_type);
                $referenceDetails = [
                    'type' => $referenceType,
                    'type_label' => self::REFERENCE_LABELS[$referenceType] ?? $referenceType,
                    'id' => $movement->reference_id,
                    'document_number' => $this->documentNumber($movement->reference),
                ];
            }

            $detailedMovements[] = [
                'id' => $movement->id,
                'created_at' => $movement->created_at->format('Y-m-d H:i:s'),
                'movement_type' => $movement->movement_type,
                'movement_type_label' => StockMovement::TYPE_LABELS[$movement->movement_type] ?? $movement->movement_type,
                'direction' => $sign > 0 ? 'in' : 'out',
                'warehouse' => [
                    'id' => $movement->warehouse?->id,
                    'name' => $movement->warehouse?->name,
                    'code' => $movement->warehouse?->code,
                ],
                'location' => $movement->location ? [
                    'id' => $movement->location->id,
                    'name' => $movement->location->name,
                    'code' => $movement->location->code,
                ] : null,
                'unit' => $movement->productUnit?->unit?->name,
                'movement_quantity' => (float) $movement->quantity,
                'movement_unit_cost' => (float) $movement->unit_cost,
                'batch_number' => $movement->batch?->batch_number,
                'serial_number' => $movement->serial?->serial_number,
                'in_quantity' => $sign > 0 ? $qty : 0.0000,
                'out_quantity' => $sign < 0 ? $qty : 0.0000,
                'unit_cost' => $qty > 0 ? round($totalCost / $qty, 4) : (float) $movement->unit_cost,
                'total_cost' => $totalCost,
                'running_balance' => $runningBalance,
                'recorded_balance_after' => $recordedBalance,
                'is_balance_aligned' => round($positionBalances[$position] - $recordedBalance, 4) === 0.0,
                'notes' => $movement->notes,
                'created_by' => $movement->creator?->full_name,
                'reference' => $referenceDetails,
            ];
        }

        $baseUnit = $product->units->firstWhere('is_base_unit', true) ?? $product->units->first();

        return [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'category' => $product->category?->name,
                'valuation_method' => $product->valuation_method,
                'current_cost_price' => (float) $product->cost_price,
                'base_unit' => $baseUnit?->unit?->name,
            ],
            'filters' => [
                'warehouse_id' => $warehouseId,
                'start_date' => $startDate?->format('Y-m-d'),
                'end_date' => $endDate?->format('Y-m-d'),
            ],
            'summary' => [
                'opening_balance' => $openingBalance,
                'opening_cost' => $openingCost,
                'total_in_quantity' => round($totalInQty, 4),
                'total_out_quantity' => round($totalOutQty, 4),
                'total_in_cost' => round($totalInCost, 4),
                'total_out_cost' => round($totalOutCost, 4),
                'closing_balance' => $runningBalance,
                'closing_cost' => round($openingCost + $totalInCost - $totalOutCost, 4),
            ],
            'movements' => $detailedMovements,
        ];
    }

    /**
     * أثر الحركة على الرصيد: 1 إضافة، و-1 خصم
     */
    protected function direction(string $movementType): int
    {
        return match (true) {
            in_array($movementType, StockMovement::INFLOW_TYPES, true) => 1,
            in_array($movementType, StockMovement::OUTFLOW_TYPES, true) => -1,
            default => 0,
        };
    }

    protected function positionKey(StockMovement $movement): string
    {
        return sprintf('%d-%s-%s', $movement->warehouse_id, $movement->location_id ?? 'null', $movement->batch_id ?? 'null');
    }

    protected function documentNumber(Model $reference): string
    {
        foreach (self::DOCUMENT_NUMBER_COLUMNS as $column) {
            if (filled($reference->getAttribute($column))) {
                return (string) $reference->getAttribute($column);
            }
        }

        return (string) $reference->getKey();
    }
}
