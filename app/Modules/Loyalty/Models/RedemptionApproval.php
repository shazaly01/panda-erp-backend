<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * موافقة مشرف على دفع مبلغ بالنقاط: لعضو محدد ومرة واحدة وخلال دقائق
 */
class RedemptionApproval extends Model
{
    protected $table = 'loy_redemption_approvals';

    protected $fillable = [
        'token',
        'member_id',
        'amount',
        'cashier_id',
        'supervisor_id',
        'expires_at',
        'used_at',
        'sales_invoice_id',
    ];

    protected function casts(): array
    {
        return [
            'member_id'        => 'integer',
            'amount'           => 'decimal:2',
            'cashier_id'       => 'integer',
            'supervisor_id'    => 'integer',
            'expires_at'       => 'datetime',
            'used_at'          => 'datetime',
            'sales_invoice_id' => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id')->withTrashed();
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id')->withTrashed();
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class)->withTrashed();
    }
}
