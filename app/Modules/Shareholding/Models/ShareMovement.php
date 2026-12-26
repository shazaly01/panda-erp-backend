<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shareholding\Enums\MovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * سجل حركة الأسهم: رصيد العضو هو مجموع حركاته دائماً، ولا يُحفظ كرقم مستقل
 */
class ShareMovement extends Model
{
    protected $table = 'shr_movements';

    protected $fillable = [
        'member_id',
        'type',
        'shares',
        'unit_value',
        'effective_date',
        'counts_from',
        'subscription_id',
        'request_id',
        'voucher_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type'           => MovementType::class,
            'shares'         => 'integer',
            'unit_value'     => 'decimal:2',
            'effective_date' => 'date',
            'counts_from'    => 'date',
            'voucher_id'     => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ShareSubscription::class, 'subscription_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MemberRequest::class, 'request_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(ShareCertificate::class, 'movement_id');
    }
}
