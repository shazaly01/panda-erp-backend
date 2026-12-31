<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Loyalty\Enums\EarnBlock;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * أثر الولاء على فاتورة نقطة بيع، بالنسب التي كانت سارية وقت البيع.
 * segment_id هي الشريحة التي سُعّرت بها الفاتورة، وفارغة إن لم يكن المشتري عضواً وقتها
 */
class LoyaltyInvoice extends Model
{
    protected $table = 'loy_invoices';

    protected $fillable = [
        'sales_invoice_id',
        'member_id',
        'segment_id',
        'level_id',
        'multiplier',
        'earn_amount',
        'earn_points',
        'point_value',
        'offer_code',
        'earn_blocked',
        'net_amount',
        'points_earned',
        'points_redeemed',
        'redeemed_amount',
        'cashier_id',
        'sold_at',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'sales_invoice_id' => 'integer',
            'member_id'        => 'integer',
            'segment_id'       => 'integer',
            'level_id'         => 'integer',
            'multiplier'       => 'decimal:2',
            'earn_amount'      => 'decimal:2',
            'earn_points'      => 'decimal:4',
            'point_value'      => 'decimal:4',
            'earn_blocked'     => EarnBlock::class,
            'net_amount'       => 'decimal:2',
            'points_earned'    => 'decimal:4',
            'points_redeemed'  => 'decimal:4',
            'redeemed_amount'  => 'decimal:2',
            'cashier_id'       => 'integer',
            'sold_at'          => 'datetime',
            'voided_at'        => 'datetime',
        ];
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class)->withTrashed();
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class)->withTrashed();
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class)->withTrashed();
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }
}
