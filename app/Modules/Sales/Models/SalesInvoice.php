<?php

declare(strict_types=1);

namespace App\Modules\Sales\Models;

use App\Models\User;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Enums\VoucherStatus;
use App\Modules\Accounting\Models\VoucherDetail;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class SalesInvoice extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'sales_invoices';

    protected $fillable = [
        'uuid',
        'invoice_number',
        'reference_number',
        'invoice_date',
        'due_date',
        'partner_id',
        'customer_name_text',
        'branch_id',
        'warehouse_id',
        'cost_center_id',
        'currency_id',
        'exchange_rate',
        'shift_id',
        'pos_table_id',
        'channel',
        'order_type',
        'table_label',
        'status',
        'payment_status',
        'posting_status',
        'posted_at',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'taxable_amount',
        'vat_amount',
        'service_charge',
        'delivery_fee',
        'total_amount',
        'paid_amount',
        'remaining_amount',
        'notes',
        'terms_conditions',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'uuid' => 'string',
        'pos_table_id' => 'integer',
        'customer_name_text' => 'string',
        'invoice_date' => 'datetime',
        'due_date' => 'date',
        'posted_at' => 'datetime',
        'exchange_rate' => 'decimal:4',
        'subtotal' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'taxable_amount' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'service_charge' => 'decimal:2',
        'delivery_fee' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'remaining_amount' => 'decimal:2',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $invoice): void {
            if (empty($invoice->uuid)) {
                $invoice->uuid = (string) Str::uuid();
            }
        });
    }

    public function getPublicUrlAttribute(): ?string
    {
        if (! $this->uuid || ! Route::has('sales.invoices.public.show')) {
            return null;
        }

        return route('sales.invoices.public.show', ['uuid' => $this->uuid]);
    }

    public function getPdfUrlAttribute(): ?string
    {
        return $this->public_url;
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class, 'shift_id');
    }

    public function posTable(): BelongsTo
    {
        return $this->belongsTo(PosTable::class, 'pos_table_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class, 'sales_invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalesInvoicePayment::class, 'sales_invoice_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class, 'sales_invoice_id');
    }

    /**
     * أثر الفاتورة على عضو الولاء: نقاطها ومستواه وقتها
     */
    public function loyalty(): HasOne
    {
        return $this->hasOne(LoyaltyInvoice::class, 'sales_invoice_id')->whereNull('voided_at');
    }

    /**
     * سطور سندات القبض المخصصة لسداد هذه الفاتورة
     */
    public function voucherAllocations(): MorphMany
    {
        return $this->morphMany(VoucherDetail::class, 'reference', 'reference_type', 'reference_id');
    }

    /**
     * إجمالي المسدد من مصدريه المعتمدين: دفعات الفاتورة المباشرة + تخصيصات سندات القبض المرحّلة
     */
    public function settledAmount(?int $excludeVoucherId = null): float
    {
        $payments = (float) $this->payments()->sum('amount');

        $allocations = (float) $this->voucherAllocations()
            ->whereHas('voucher', function ($query) use ($excludeVoucherId): void {
                $query->where('status', VoucherStatus::Posted->value)
                    ->when($excludeVoucherId, fn ($q) => $q->whereKeyNot($excludeVoucherId));
            })
            ->sum('amount');

        return round($payments + $allocations, 2);
    }

    /**
     * إعادة احتساب المسدد والمتبقي وحالة السداد من المصدر الموحد
     * ($pendingAmount: مبلغ سند قيد الترحيل لم تُحدَّث حالته بعد)
     */
    public function refreshSettlement(?int $excludeVoucherId = null, float $pendingAmount = 0.0): void
    {
        $total = round((float) $this->total_amount, 2);
        $paid = round($this->settledAmount($excludeVoucherId) + $pendingAmount, 2);

        $this->update([
            'paid_amount'      => $paid,
            'remaining_amount' => max(0.0, round($total - $paid, 2)),
            'payment_status'   => self::resolvePaymentStatus($total, $paid),
        ]);
    }

    public static function resolvePaymentStatus(float $total, float $paid): string
    {
        if ($total > 0 && $paid >= $total - 0.009) {
            return 'paid';
        }

        return $paid > 0 ? 'partially_paid' : 'unpaid';
    }
}