<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\User;
use App\Modules\Accounting\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Loan extends Model
{
    use SoftDeletes;

    protected $table = 'hr_loans';

    protected $fillable = [
        'employee_id',
        'amount',
        'reason',
        'voucher_id', // رقم سند الصرف المحاسبي
        'deduction_start_date',
        'installments_count',
        'status',
        'approved_by',
    ];

    protected $casts = [
        'amount'               => 'decimal:2',
        'deduction_start_date' => 'date',
        'installments_count'   => 'integer',
        'voucher_id'           => 'integer',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * سند الصرف المحاسبي المرتبط بتسليم السلفة للموظف
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    /**
     * الأقساط المرتبطة بهذه السلفة
     */
    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('due_month', 'asc')->orderBy('id', 'asc');
    }
}
