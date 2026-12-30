<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * الفترة التي تكون فيها عهدة القسم على طباخ واحد، من استلامه إلى التسليم أو الجرد التالي
 */
class KitchenShift extends Model
{
    protected $table = 'kit_shifts';

    protected $fillable = [
        'section_id',
        'cook_id',
        'previous_shift_id',
        'opened_at',
        'closed_at',
        'opened_by',
        'closed_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'section_id'        => 'integer',
            'cook_id'           => 'integer',
            'previous_shift_id' => 'integer',
            'opened_at'         => 'datetime',
            'closed_at'         => 'datetime',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(KitchenSection::class, 'section_id')->withTrashed();
    }

    public function cook(): BelongsTo
    {
        return $this->belongsTo(Cook::class, 'cook_id')->withTrashed();
    }

    public function counts(): HasMany
    {
        return $this->hasMany(KitchenShiftCount::class, 'shift_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(KitchenMovement::class, 'shift_id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
