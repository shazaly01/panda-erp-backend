<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * استخدام عرض في فاتورة، بقيمته وتكلفته، ومنه تُحسب حدود الاستخدام ونتيجة العرض
 */
class OfferUse extends Model
{
    protected $table = 'loy_offer_uses';

    protected $fillable = [
        'offer_id',
        'sales_invoice_id',
        'member_id',
        'segment_id',
        'times',
        'discount_amount',
        'sales_amount',
        'cost_amount',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'offer_id'         => 'integer',
            'sales_invoice_id' => 'integer',
            'member_id'        => 'integer',
            'segment_id'       => 'integer',
            'times'            => 'integer',
            'discount_amount'  => 'decimal:2',
            'sales_amount'     => 'decimal:2',
            'cost_amount'      => 'decimal:2',
            'used_at'          => 'datetime',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class)->withTrashed();
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class)->withTrashed();
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }
}
