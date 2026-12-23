<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\HR\Enums\DeductionStage;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Enums\SalaryRuleSystemSource;
use App\Modules\HR\Enums\SalaryRuleType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalaryRule extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'category',
        'deduction_stage',
        'type',
        'system_source',
        'value',
        'percentage_of_code',
        'formula_expression',
        'account_id',
        'credit_account_id',
        'account_mapping_key',
        'credit_account_mapping_key',
        'is_active',
        'description',
    ];

    protected $casts = [
        'category'          => SalaryRuleCategory::class,
        'deduction_stage'   => DeductionStage::class,
        'type'              => SalaryRuleType::class,
        'system_source'     => SalaryRuleSystemSource::class,
        'value'             => 'decimal:4',
        'account_id'        => 'integer',
        'credit_account_id' => 'integer',
        'is_active'         => 'boolean',
    ];

    public function brackets(): HasMany
    {
        return $this->hasMany(SalaryRuleBracket::class, 'salary_rule_id')
            ->orderBy('sequence', 'asc')
            ->orderBy('min_amount', 'asc');
    }

    /**
     * الحساب المحاسبي المباشر من شجرة الحسابات (مصروف أو التزام)
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * الحساب الدائن المباشر لمساهمات الشركة (حساب الالتزام/الهيئة)
     */
    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'credit_account_id');
    }

    public function accountMapping(): BelongsTo
    {
        return $this->belongsTo(AccountMapping::class, 'account_mapping_key', 'key');
    }

    public function creditAccountMapping(): BelongsTo
    {
        return $this->belongsTo(AccountMapping::class, 'credit_account_mapping_key', 'key');
    }
}
