<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\CustodyCondition;
use App\Modules\HR\Enums\CustodyStatus;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * جزء من كمية العهدة في مكان واحد: في مخزن العهد، أو عند موظف، أو تحت الصيانة...
 */
class CustodyHolding extends Model
{
    protected $table = 'hr_custody_holdings';

    protected $fillable = [
        'custody_id',
        'status',
        'employee_id',
        'warehouse_id',
        'condition',
        'quantity',
        'received_date',
        'return_date',
    ];

    protected $casts = [
        'custody_id' => 'integer',
        'status' => CustodyStatus::class,
        'employee_id' => 'integer',
        'warehouse_id' => 'integer',
        'condition' => CustodyCondition::class,
        'quantity' => 'integer',
        'received_date' => 'date',
        'return_date' => 'date',
    ];

    public function custody(): BelongsTo
    {
        return $this->belongsTo(Custody::class, 'custody_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * ما في ذمة الموظف الآن (العهد المحذوفة لا تُحسب)
     */
    public function scopeHeldBy(Builder $query, int $employeeId): Builder
    {
        return $query->where('employee_id', $employeeId)
            ->where('status', CustodyStatus::Assigned->value)
            ->whereHas('custody');
    }
}
