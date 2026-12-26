<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShareCertificate extends Model
{
    public const ACTIVE = 'active';
    public const CANCELLED = 'cancelled';

    protected $table = 'shr_certificates';

    protected $fillable = [
        'number',
        'member_id',
        'serial_from',
        'serial_to',
        'shares_count',
        'unit_value',
        'issued_at',
        'status',
        'cancelled_at',
        'cancel_reason',
        'movement_id',
    ];

    protected function casts(): array
    {
        return [
            'serial_from'  => 'integer',
            'serial_to'    => 'integer',
            'shares_count' => 'integer',
            'unit_value'   => 'decimal:2',
            'issued_at'    => 'date',
            'cancelled_at' => 'date',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(ShareMovement::class, 'movement_id');
    }
}
