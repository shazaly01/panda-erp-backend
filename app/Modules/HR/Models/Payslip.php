<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payslip extends Model
{
    use HasFactory;

    protected $fillable = [
        'payroll_batch_id',
        'employee_id',
        'basic_salary',
        'total_allowances',
        'total_deductions',
        'net_before_post_deductions',
        'post_net_deductions',
        'net_salary',
        'previous_unpaid_balance',
        'paid_amount',
        'paid_for_current',
        'paid_for_arrears',
        'remaining_amount',
        'closing_unpaid_balance',
        'payment_method',
        'details',
    ];

    protected $casts = [
        'basic_salary'               => 'decimal:2',
        'total_allowances'           => 'decimal:2',
        'total_deductions'           => 'decimal:2',
        'net_before_post_deductions' => 'decimal:2',
        'post_net_deductions'        => 'decimal:2',
        'net_salary'                 => 'decimal:2',
        'previous_unpaid_balance'    => 'decimal:2',
        'paid_amount'                => 'decimal:2',
        'paid_for_current'           => 'decimal:2',
        'paid_for_arrears'           => 'decimal:2',
        'remaining_amount'           => 'decimal:2',
        'closing_unpaid_balance'     => 'decimal:2',
        'payment_method'             => PaymentMethod::class,
        'details'                    => 'array',
    ];

    /**
     * دفعة مسير الرواتب التابع لها هذا السجل
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(PayrollBatch::class, 'payroll_batch_id');
    }

    /**
     * الموظف صاحب قسيمة الراتب
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * التسويات التي خفضت المتبقي من هذه القسيمة في مسيرات لاحقة
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(PayslipSettlement::class, 'target_payslip_id');
    }
}