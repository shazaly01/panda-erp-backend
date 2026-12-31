<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Loyalty\Enums\PointMovementType;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * حركة نقاط. لا تُعدّل ولا تُحذف: كل تصحيح حركة جديدة بالفرق، فيبقى الرصيد قابلاً للمراجعة
 */
class PointMovement extends Model
{
    protected $table = 'loy_point_movements';

    protected $fillable = ['member_id', 'type', 'points', 'sales_invoice_id', 'reason', 'happened_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'member_id'        => 'integer',
            'type'             => PointMovementType::class,
            'points'           => 'decimal:4',
            'sales_invoice_id' => 'integer',
            'happened_at'      => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('حركات النقاط لا تُعدّل.'));
        static::deleting(fn () => throw new LogicException('حركات النقاط لا تُحذف.'));
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
