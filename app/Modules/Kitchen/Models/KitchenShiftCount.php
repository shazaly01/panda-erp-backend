<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Modules\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * استلام مادة وتسليمها في وردية. كل الكميات بالوحدة الأساسية للصنف.
 */
class KitchenShiftCount extends Model
{
    protected $table = 'kit_shift_counts';

    protected $fillable = [
        'shift_id',
        'product_id',
        'opening_quantity',
        'gap_quantity',
        'counted_quantity',
        'is_shared',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'shift_id'         => 'integer',
            'product_id'       => 'integer',
            'opening_quantity' => 'decimal:6',
            'gap_quantity'     => 'decimal:6',
            'counted_quantity' => 'decimal:6',
            'is_shared'        => 'boolean',
            'unit_cost'        => 'decimal:6',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(KitchenShift::class, 'shift_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
