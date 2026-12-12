<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\Accounting\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PayslipSettlement extends Model
{
    use SoftDeletes;

    protected $table = 'hr_payslip_settlements';

    protected $fillable = [
        'source_batch_id',
        'voucher_id',
        'target_payslip_id',
        'employee_id',
        'amount',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(PayrollBatch::class, 'source_batch_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    public function targetPayslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class, 'target_payslip_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
