<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Models\User;
use App\Modules\Inventory\Models\Product;
use App\Modules\Kitchen\Enums\MovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * حركة مادة داخل القسم للمتابعة فقط، بالوحدة الأساسية: موجبة لما دخل وسالبة لما خرج
 */
class KitchenMovement extends Model
{
    protected $table = 'kit_movements';

    protected $fillable = [
        'section_id',
        'shift_id',
        'product_id',
        'type',
        'quantity',
        'unit_cost',
        'sold_product_id',
        'sold_quantity',
        'is_unattended',
        'reference_type',
        'reference_id',
        'warehouse_id',
        'journal_entry_id',
        'happened_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'section_id'      => 'integer',
            'shift_id'        => 'integer',
            'product_id'      => 'integer',
            'type'            => MovementType::class,
            'quantity'        => 'decimal:6',
            'unit_cost'       => 'decimal:6',
            'sold_product_id' => 'integer',
            'sold_quantity'   => 'decimal:6',
            'is_unattended'   => 'boolean',
            'happened_at'     => 'datetime',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(KitchenSection::class, 'section_id')->withTrashed();
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(KitchenShift::class, 'shift_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function soldProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'sold_product_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
