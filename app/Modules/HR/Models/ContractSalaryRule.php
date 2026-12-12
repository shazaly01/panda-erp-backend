<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContractSalaryRule extends Model
{
    use SoftDeletes;

    protected $table = 'hr_contract_salary_rules';

    protected $fillable = [
        'contract_id',
        'salary_rule_id',
        'value',
        'start_date',
        'end_date',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'value'      => 'decimal:4',
        'start_date' => 'date',
        'end_date'   => 'date',
        'is_active'  => 'boolean',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function salaryRule(): BelongsTo
    {
        return $this->belongsTo(SalaryRule::class, 'salary_rule_id');
    }

    /**
     * نطاق جلب البنود السارية ضمن تواريخ فترة مالية محددة
     */
    public function scopeEffectiveForPeriod(Builder $query, string $startDate, string $endDate): Builder
    {
        return $query->where('is_active', true)
            ->where(function (Builder $q) use ($endDate): void {
                $q->whereNull('start_date')
                  ->orWhere('start_date', '<=', $endDate);
            })
            ->where(function (Builder $q) use ($startDate): void {
                $q->whereNull('end_date')
                  ->orWhere('end_date', '>=', $startDate);
            });
    }
}
