<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * قسم مطبخ داخل مركز تكلفة (مطعم): تُصرف إليه المواد فتصير مصروفاً، ثم تُتابع كمياتها مع طباخيه
 */
class KitchenSection extends Model
{
    use SoftDeletes;

    protected $table = 'kit_sections';

    protected $fillable = [
        'name',
        'cost_center_id',
        'expense_account_id',
        'tolerance_percent',
        'show_expected',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'cost_center_id'     => 'integer',
            'expense_account_id' => 'integer',
            'tolerance_percent'  => 'decimal:2',
            'show_expected'      => 'boolean',
            'is_active'          => 'boolean',
        ];
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class)->withTrashed();
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(KitchenSectionItem::class, 'section_id')->orderBy('id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(KitchenShift::class, 'section_id');
    }

    public function openShift(): HasOne
    {
        return $this->hasOne(KitchenShift::class, 'section_id')->whereNull('closed_at');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(KitchenMovement::class, 'section_id');
    }
}
