<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\User;
use App\Modules\HR\Enums\AppraisalGrade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * تقييم موظف في شهر: التقديرات الشهرية، ونتيجته الثابتة بعد الإقفال
 */
class MonthlyAppraisal extends Model
{
    protected $table = 'hr_monthly_appraisals';

    protected $fillable = [
        'employee_id',
        'month',
        'supervisor_grade',
        'supervisor_note',
        'supervisor_rated_by',
        'manager_grades',
        'manager_note',
        'manager_rated_by',
        'total',
        'result',
        'closed_at',
        'closed_by',
        'reopen_reason',
        'reopened_at',
        'reopened_by',
    ];

    protected $casts = [
        'supervisor_grade' => AppraisalGrade::class,
        'manager_grades'   => 'array',
        'total'            => 'float',
        'result'           => 'array',
        'closed_at'        => 'datetime',
        'reopened_at'      => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function supervisorRater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_rated_by');
    }

    public function managerRater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_rated_by');
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNotNull('closed_at');
    }
}
