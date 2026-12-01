<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Models\User;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Sales\Models\PosShift;
use App\Modules\Sales\Models\PosTerminal;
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
                        $userQuery->where('name', 'like', "%{$search}%");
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

            $terminal = null;
            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
            $warehouseId = ! empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;

            if (! empty($data['pos_terminal_id'])) {
                $terminal = PosTerminal::lockForUpdate()->find((int) $data['pos_terminal_id']);

                if (! $terminal) {
                    throw new RuntimeException('نقطة البيع المحددة غير موجودة بالنظام.');
                }

                if (! $terminal->is_active) {
                    throw new RuntimeException('نقطة البيع المحددة موقوفة حالياً ولا يمكن فتح وردية عليها.');
                }

                $user = User::find($userId);
                $isSuperAdmin = $user && $user->hasRole('Super Admin');

                if (! $isSuperAdmin && ! $terminal->isUserAllowed($userId)) {
                    throw new RuntimeException('ليس لديك صلاحية لفتح وردية على نقطة البيع المحددة.');
                }

                $terminalOccupied = PosShift::where('pos_terminal_id', $terminal->id)
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->exists();

                if ($terminalOccupied) {
                    throw new RuntimeException('توجد وردية مفتوحة حالياً على نقطة البيع هذه، يجب إغلاقها أولاً قبل فتح وردية جديدة عليها.');
                }

                // توريث المستودع والفرع من نقطة البيع لضمان عدم تداخل المخازن بين الأنشطة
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