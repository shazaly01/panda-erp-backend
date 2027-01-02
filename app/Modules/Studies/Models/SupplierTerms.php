<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Core\Models\Partner;
use App\Modules\Studies\Enums\CommissionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ما اتُّفق عليه مع المورد من عمولة
 */
class SupplierTerms extends Model
{
    protected $table = 'std_supplier_terms';

    protected $fillable = ['supplier_id', 'commission_type', 'commission_value', 'covers_repeat_orders', 'notes', 'updated_by'];

    protected function casts(): array
    {
        return [
            'supplier_id'          => 'integer',
            'commission_type'      => CommissionType::class,
            'commission_value'     => 'decimal:2',
            'covers_repeat_orders' => 'boolean',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'supplier_id')->withTrashed();
    }

    public function commissionOn(float $dealAmount): float
    {
        return $this->commission_type === CommissionType::Fixed
            ? (float) $this->commission_value
            : round($dealAmount * (float) $this->commission_value / 100, 2);
    }
}
