<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalaryRuleBracket extends Model
{
    use SoftDeletes;

    protected $table = 'salary_rule_brackets';

    protected $fillable = [
        'salary_rule_id',
        'min_amount',
        'max_amount',
        'rate',
        'fixed_amount',
        'sequence',
    ];

    protected $casts = [
        'min_amount'   => 'decimal:2',
        'max_amount'   => 'decimal:2',
        'rate'         => 'decimal:4',
        'fixed_amount' => 'decimal:2',
        'sequence'     => 'integer',
    ];

    public function salaryRule(): BelongsTo
    {
        return $this->belongsTo(SalaryRule::class, 'salary_rule_id');
    }
}
