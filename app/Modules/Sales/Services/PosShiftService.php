<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Models\User;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Sales\Models\PosShift;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Models\SalesInvoicePayment;
use App\Modules\Sales\Models\SalesReturnPayment;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PosShiftService
{
    public function __construct(
        protected SequenceService $sequenceService
    ) {}

    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = PosShift::query()
            ->with([
                'user',
                'warehouse',
                'closedBy',
                'terminal',
            ])
            ->withCount([
                'invoices',
                'payments',
                'returns',
                'returnPayments',
            ]);

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('shift_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('user', function (Builder $userQuery) use ($search): void {
                        $userQuery->where('full_name', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%");
                    })
                    ->orWhereHas('terminal', function (Builder $terminalQuery) use ($search): void {
                        $terminalQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (! empty($filters['pos_terminal_id'])) {
            $query->where('pos_terminal_id', (int) $filters['pos_terminal_id']);
        }

        if (! empty($filters['warehouse_id'])) {
            $query->where('warehouse_id', (int) $filters['warehouse_id']);
        }

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('opened_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('opened_at', '<=', $filters['date_to']);
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    public function find(int $id): PosShift
    {
        return PosShift::with(array_merge(
            $this->shiftRelations(),
            [
                'invoices.partner',
                'payments',
                'returns.partner',
                'returnPayments',
            ]
        ))->findOrFail($id);
    }

    public function getCurrentOpenShift(int $userId, ?int $branchId = null): ?PosShift
    {
        $query = PosShift::query()
            ->with($this->shiftRelations())
            ->where('user_id', $userId)
            ->where('status', 'open');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $query->latest('opened_at')->first();
    }

    public function open(array $data, int $userId): PosShift
    {
        return DB::transaction(function () use ($data, $userId): PosShift {
            $hasOpenShift = PosShift::where('user_id', $userId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->exists();

            if ($hasOpenShift) {
                throw new RuntimeException('لديك بالفعل وردية مفتوحة حالياً، يجب إغلاقها أولاً قبل فتح وردية جديدة.');
            }

            $user = User::find($userId);
            $terminal = null;
            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            $warehouseId = ! empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;

            $terminalId = ! empty($data['pos_terminal_id'])
                ? (int) $data['pos_terminal_id']
                : ($user?->default_pos_terminal_id ? (int) $user->default_pos_terminal_id : null);

            if ($terminalId !== null && $terminalId > 0) {
                $terminal = PosTerminal::find($terminalId);

                if (! $terminal) {
                    throw new RuntimeException('نقطة البيع المحددة غير موجودة بالنظام.');
                }

                if (! $terminal->is_active) {
                    throw new RuntimeException('نقطة البيع المحددة موقوفة حالياً ولا يمكن فتح وردية عليها.');
                }

                $isSuperAdmin = $user && $user->hasRole('Super Admin');

                if (! $isSuperAdmin && ! $terminal->isUserAllowed($userId)) {
                    throw new RuntimeException('ليس لديك صلاحية لفتح وردية على نقطة البيع المحددة.');
                }

                // السماح بتعدد الكاشيرات والورديات المتزامنة على نفس نقطة البيع دون قفل النقطة على مستخدم واحد
                // توريث المستودع والفرع من نقطة البيع لضمان عزل الأنشطة والمخازن
                $warehouseId = (int) $terminal->warehouse_id;
                $branchId = $terminal->branch_id !== null ? (int) $terminal->branch_id : $branchId;
            }

            $openedAt = Carbon::now();

            $shiftNumber = $this->sequenceService->generateNumber(
                'pos_shift',
                $branchId,
                null,
                $openedAt->toDateString()
            );

            $openingCash = isset($data['opening_cash']) ? round((float) $data['opening_cash'], 2) : 0.00;

            $shift = PosShift::create([
                'shift_number' => $shiftNumber,
                'user_id' => $userId,
                'pos_terminal_id' => $terminal?->id,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'status' => 'open',
                'opening_cash' => $openingCash,
                'closing_cash' => null,
                'actual_cash' => null,
                'difference' => 0.00,
                'total_sales' => 0.00,
                'total_returns' => 0.00,
                'total_cash' => 0.00,
                'total_card' => 0.00,
                'opened_at' => $openedAt,
                'closed_at' => null,
                'closed_by' => null,
                'notes' => $data['notes'] ?? null,
            ]);

            return $shift->load($this->shiftRelations());
        });
    }

    public function close(PosShift $shift, array $data, int $userId): PosShift
    {
        if ($shift->status !== 'open') {
            throw new RuntimeException('الوردية مغلقة بالفعل مسبقاً.');
        }

        return DB::transaction(function () use ($shift, $data, $userId): PosShift {
            $totals = $this->calculateShiftTotals($shift);

            $actualCash = round((float) $data['actual_cash'], 2);
            $expectedCash = round((float) $shift->opening_cash + $totals['net_cash'], 2);
            $difference = round($actualCash - $expectedCash, 2);

            $shift->update([
                'status' => 'closed',
                'closing_cash' => $expectedCash,
                'actual_cash' => $actualCash,
                'difference' => $difference,
                'total_sales' => $totals['total_sales'],
                'total_returns' => $totals['total_returns'],
                'total_cash' => $totals['net_cash'],
                'total_card' => $totals['net_card'],
                'closed_at' => Carbon::now(),
                'closed_by' => $userId,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $shift->notes,
            ]);

            return $this->find($shift->id);
        });
    }

    public function calculateShiftTotals(PosShift $shift): array
    {
        // 1. إجمالي المبيعات المؤكدة (استبعاد المسودات المعلّقة والفواتير الملغاة)
        $totalSales = (float) $shift->invoices()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->sum('total_amount');

        // عدد السلال المعلّقة أو الطاولات المفتوحة داخل الوردية
        $draftInvoicesCount = $shift->invoices()
            ->where('status', 'draft')
            ->count();

        // 2. إجمالي المرتجعات المؤكدة (استبعاد المسودات والمرتجعات الملغاة)
        $totalReturns = (float) $shift->returns()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->sum('total_amount');

        // 3. مقبوضات المبيعات النقدية والبنكية (شبكة/بطاقة + تحويل بنكي) للفواتير المؤكدة فقط
        $validInvoicePaymentScope = static function (Builder $query) use ($shift): void {
            $query->where('shift_id', $shift->id)
                ->whereHas('invoice', static function (Builder $invoiceQuery): void {
                    $invoiceQuery->whereNotIn('status', ['draft', 'cancelled']);
                });
        };

        $cashSalesPayments = (float) SalesInvoicePayment::query()
            ->tap($validInvoicePaymentScope)
            ->where('payment_method', 'cash')
            ->sum('amount');

        $cardOnlySalesPayments = (float) SalesInvoicePayment::query()
            ->tap($validInvoicePaymentScope)
            ->where('payment_method', 'card')
            ->sum('amount');

        $bankTransferSalesPayments = (float) SalesInvoicePayment::query()
            ->tap($validInvoicePaymentScope)
            ->where('payment_method', 'bank_transfer')
            ->sum('amount');

        // المدفوع بنقاط الولاء: يفسّر الفرق بين المبيعات والمقبوضات، ولا يدخل النقد ولا البنك
        $pointsSalesPayments = (float) SalesInvoicePayment::query()
            ->tap($validInvoicePaymentScope)
            ->where('payment_method', 'points')
            ->sum('amount');

        $cardSalesPayments = round($cardOnlySalesPayments + $bankTransferSalesPayments, 2);

        // 4. مدفوعات استرداد المرتجعات النقدية والبنكية (شبكة/بطاقة + تحويل بنكي) للمرتجعات المؤكدة فقط
        $validReturnPaymentScope = static function (Builder $query) use ($shift): void {
            $query->where('shift_id', $shift->id)
                ->whereHas('salesReturn', static function (Builder $returnQuery): void {
                    $returnQuery->whereNotIn('status', ['draft', 'cancelled']);
                });
        };

        $cashReturnRefunds = (float) SalesReturnPayment::query()
            ->tap($validReturnPaymentScope)
            ->where('payment_method', 'cash')
            ->sum('amount');

        $cardOnlyReturnRefunds = (float) SalesReturnPayment::query()
            ->tap($validReturnPaymentScope)
            ->where('payment_method', 'card')
            ->sum('amount');

        $bankTransferReturnRefunds = (float) SalesReturnPayment::query()
            ->tap($validReturnPaymentScope)
            ->where('payment_method', 'bank_transfer')
            ->sum('amount');

        $cardReturnRefunds = round($cardOnlyReturnRefunds + $bankTransferReturnRefunds, 2);

        // 5. صافي النقد وصافي البنك (شبكة + تحويل بنكي) للوردية
        $netCash = round($cashSalesPayments - $cashReturnRefunds, 2);
        $netCard = round($cardSalesPayments - $cardReturnRefunds, 2);
        $expectedCash = round((float) $shift->opening_cash + $netCash, 2);

        return [
            'total_sales' => round($totalSales, 2),
            'total_returns' => round($totalReturns, 2),
            'draft_invoices_count' => $draftInvoicesCount,
            'cash_sales' => round($cashSalesPayments, 2),
            'card_sales' => $cardSalesPayments,
            'card_only_sales' => round($cardOnlySalesPayments, 2),
            'bank_transfer_sales' => round($bankTransferSalesPayments, 2),
            'points_sales' => round($pointsSalesPayments, 2),
            'cash_refunds' => round($cashReturnRefunds, 2),
            'card_refunds' => $cardReturnRefunds,
            'card_only_refunds' => round($cardOnlyReturnRefunds, 2),
            'bank_transfer_refunds' => round($bankTransferReturnRefunds, 2),
            'net_cash' => $netCash,
            'net_card' => $netCard,
            'expected_cash' => $expectedCash,
        ];
    }

    /**
     * استخراج تحليل مبيعات الوردية مجمّعاً حسب التصنيف والأصناف والوحدات مع تسوية الفواتير والمرتجعات
     *
     * @return array<string, mixed>
     */
    public function getShiftSalesBreakdown(PosShift $shift): array
    {
        $rows = SalesInvoiceItem::query()
            ->join('sales_invoices', 'sales_invoice_items.sales_invoice_id', '=', 'sales_invoices.id')
            ->leftJoin('inventory_products', 'sales_invoice_items.product_id', '=', 'inventory_products.id')
            ->leftJoin('inventory_categories', 'inventory_products.category_id', '=', 'inventory_categories.id')
            ->leftJoin('inventory_units', 'sales_invoice_items.unit_id', '=', 'inventory_units.id')
            ->where('sales_invoices.shift_id', $shift->id)
            ->whereNull('sales_invoices.deleted_at')
            ->whereNull('sales_invoice_items.deleted_at')
            ->whereNotIn('sales_invoices.status', ['draft', 'cancelled'])
            ->selectRaw('
                inventory_categories.id as category_id,
                inventory_categories.name as category_name,
                inventory_categories.code as category_code,
                sales_invoice_items.product_id as product_id,
                inventory_products.name as product_name,
                inventory_products.sku as product_sku,
                sales_invoice_items.unit_id as unit_id,
                inventory_units.name as unit_name,
                inventory_units.symbol as unit_symbol,
                COUNT(sales_invoice_items.id) as lines_count,
                COALESCE(SUM(sales_invoice_items.quantity), 0) as total_quantity,
                COALESCE(SUM(sales_invoice_items.subtotal), 0) as total_subtotal,
                COALESCE(SUM(sales_invoice_items.discount_amount), 0) as total_discount,
                COALESCE(SUM(sales_invoice_items.tax_amount), 0) as total_tax,
                COALESCE(SUM(sales_invoice_items.total_amount), 0) as total_amount
            ')
            ->groupBy([
                'inventory_categories.id',
                'inventory_categories.name',
                'inventory_categories.code',
                'sales_invoice_items.product_id',
                'inventory_products.name',
                'inventory_products.sku',
                'sales_invoice_items.unit_id',
                'inventory_units.name',
                'inventory_units.symbol',
            ])
            ->orderByDesc('total_amount')
            ->orderBy('inventory_products.name')
            ->get();

        $invoiceStats = $shift->invoices()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->selectRaw('
                COUNT(*) as invoices_count,
                COALESCE(SUM(discount_amount), 0) as header_discount_amount,
                COALESCE(SUM(vat_amount), 0) as vat_amount,
                COALESCE(SUM(service_charge), 0) as service_charge,
                COALESCE(SUM(delivery_fee), 0) as delivery_fee,
                COALESCE(SUM(total_amount), 0) as gross_sales
            ')
            ->first();

        $returnStats = $shift->returns()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->selectRaw('
                COUNT(*) as returns_count,
                COALESCE(SUM(total_amount), 0) as total_returns
            ')
            ->first();

        $categoriesMap = [];
        $itemsSubtotal = 0.0;
        $itemsDiscount = 0.0;
        $itemsTax = 0.0;
        $itemsTotal = 0.0;
        $totalQuantity = 0.0;
        $totalDistinctItems = 0;

        foreach ($rows as $row) {
            $categoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $categoryKey = $categoryId !== null ? (string) $categoryId : 'uncategorized';

            if (! isset($categoriesMap[$categoryKey])) {
                $categoriesMap[$categoryKey] = [
                    'category_id' => $categoryId,
                    'category_name' => $row->category_name ?: 'بدون تصنيف',
                    'category_code' => $row->category_code,
                    'items_count' => 0,
                    'total_quantity' => 0.0,
                    'total_subtotal' => 0.0,
                    'total_discount' => 0.0,
                    'total_tax' => 0.0,
                    'total_amount' => 0.0,
                    'percentage' => 0.0,
                    'items' => [],
                ];
            }

            $qty = round((float) $row->total_quantity, 4);
            $sub = round((float) $row->total_subtotal, 2);
            $disc = round((float) $row->total_discount, 2);
            $tax = round((float) $row->total_tax, 2);
            $amount = round((float) $row->total_amount, 2);
            $avgUnitPrice = $qty > 0 ? round($amount / $qty, 2) : 0.0;

            $categoriesMap[$categoryKey]['items_count']++;
            $categoriesMap[$categoryKey]['total_quantity'] = round($categoriesMap[$categoryKey]['total_quantity'] + $qty, 4);
            $categoriesMap[$categoryKey]['total_subtotal'] = round($categoriesMap[$categoryKey]['total_subtotal'] + $sub, 2);
            $categoriesMap[$categoryKey]['total_discount'] = round($categoriesMap[$categoryKey]['total_discount'] + $disc, 2);
            $categoriesMap[$categoryKey]['total_tax'] = round($categoriesMap[$categoryKey]['total_tax'] + $tax, 2);
            $categoriesMap[$categoryKey]['total_amount'] = round($categoriesMap[$categoryKey]['total_amount'] + $amount, 2);

            $categoriesMap[$categoryKey]['items'][] = [
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name ?: "صنف #{$row->product_id}",
                'product_sku' => $row->product_sku,
                'unit_id' => $row->unit_id !== null ? (int) $row->unit_id : null,
                'unit_name' => $row->unit_name,
                'unit_symbol' => $row->unit_symbol,
                'lines_count' => (int) $row->lines_count,
                'quantity' => $qty,
                'average_unit_price' => $avgUnitPrice,
                'total_subtotal' => $sub,
                'total_discount' => $disc,
                'total_tax' => $tax,
                'total_amount' => $amount,
                'percentage_of_category' => 0.0,
                'percentage_of_total' => 0.0,
            ];

            $itemsSubtotal = round($itemsSubtotal + $sub, 2);
            $itemsDiscount = round($itemsDiscount + $disc, 2);
            $itemsTax = round($itemsTax + $tax, 2);
            $itemsTotal = round($itemsTotal + $amount, 2);
            $totalQuantity = round($totalQuantity + $qty, 4);
            $totalDistinctItems++;
        }

        $categories = array_values($categoriesMap);

        usort($categories, static function (array $a, array $b): int {
            $amountCmp = $b['total_amount'] <=> $a['total_amount'];
            if ($amountCmp !== 0) {
                return $amountCmp;
            }

            return strcmp((string) $a['category_name'], (string) $b['category_name']);
        });

        foreach ($categories as &$category) {
            $catTotal = $category['total_amount'];
            $category['percentage'] = $itemsTotal > 0 ? round(($catTotal / $itemsTotal) * 100, 1) : 0.0;

            usort($category['items'], static function (array $a, array $b): int {
                $amountCmp = $b['total_amount'] <=> $a['total_amount'];
                if ($amountCmp !== 0) {
                    return $amountCmp;
                }

                return strcmp((string) $a['product_name'], (string) $b['product_name']);
            });

            foreach ($category['items'] as &$item) {
                $item['percentage_of_category'] = $catTotal > 0 ? round(($item['total_amount'] / $catTotal) * 100, 1) : 0.0;
                $item['percentage_of_total'] = $itemsTotal > 0 ? round(($item['total_amount'] / $itemsTotal) * 100, 1) : 0.0;
            }
            unset($item);
        }
        unset($category);

        $grossSales = round((float) ($invoiceStats->gross_sales ?? 0.0), 2);
        $totalReturns = round((float) ($returnStats->total_returns ?? 0.0), 2);

        return [
            'summary' => [
                'invoices_count' => (int) ($invoiceStats->invoices_count ?? 0),
                'returns_count' => (int) ($returnStats->returns_count ?? 0),
                'categories_count' => count($categories),
                'items_count' => $totalDistinctItems,
                'total_quantity' => $totalQuantity,
                'items_subtotal' => $itemsSubtotal,
                'items_discount' => $itemsDiscount,
                'items_tax' => $itemsTax,
                'items_total' => $itemsTotal,
                'invoice_discounts_total' => round((float) ($invoiceStats->header_discount_amount ?? 0.0), 2),
                'service_charge_total' => round((float) ($invoiceStats->service_charge ?? 0.0), 2),
                'delivery_fee_total' => round((float) ($invoiceStats->delivery_fee ?? 0.0), 2),
                'vat_total' => round((float) ($invoiceStats->vat_amount ?? 0.0), 2),
                'gross_sales' => $grossSales,
                'total_returns' => $totalReturns,
                'net_sales' => round($grossSales - $totalReturns, 2),
            ],
            'categories' => $categories,
        ];
    }

    /**
     * العلاقات القياسية المحمّلة مع الوردية لتزويد شاشة الكاشير بكامل إعدادات نقطة البيع
     *
     * @return array<int, string>
     */
    protected function shiftRelations(): array
    {
        return [
            'user',
            'warehouse',
            'closedBy',
            'terminal.warehouse',
            'terminal.costCenter',
            'terminal.priceList',
            'terminal.box',
            'terminal.bankAccount',
            'terminal.defaultPartner',
        ];
    }
}