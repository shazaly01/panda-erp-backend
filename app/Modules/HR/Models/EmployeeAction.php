<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\User;
use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\EmployeeActionType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\ExitReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * قرار وظيفي: نقل أو ترقية أو إنهاء خدمة أو إعادة للخدمة، مع الوضع قبله وبعده.
 * القسم والوظيفة يُسجلان في كل قرار ولو لم يتغيرا، فسجل القرارات هو تاريخ الموظف.
 */
class EmployeeAction extends Model
{
    use SoftDeletes;

    protected $table = 'hr_employee_actions';

    protected $fillable = [
        'number', 'type', 'employee_id', 'status',
        'effective_date', 'execute_on', 'exit_reason', 'reason',
        'from_department_id', 'to_department_id',
        'from_position_id', 'to_position_id',
        'from_manager_id', 'to_manager_id',
        'from_status', 'to_status',
        'from_salary', 'to_salary',
        'from_contract_id', 'to_contract_id',
        'ends_supervision', 'team_manager_id', 'switches_account', 'deducts_loans',
        'gratuity_amount', 'payroll_input_id', 'disciplinary_action_id',
        'undo',
        'created_by', 'approved_by', 'approved_at', 'executed_at', 'execution_error',
        'closed_by', 'closed_at', 'close_reason',
    ];

    protected $casts = [
        'type'             => EmployeeActionType::class,
        'status'           => EmployeeActionStatus::class,
        'exit_reason'      => ExitReason::class,
        'from_status'      => EmployeeStatus::class,
        'to_status'        => EmployeeStatus::class,
        'effective_date'   => 'date',
        'execute_on'       => 'date',
        'from_salary'      => 'float',
        'to_salary'        => 'float',
        'gratuity_amount'  => 'float',
        'ends_supervision' => 'boolean',
        'switches_account' => 'boolean',
        'deducts_loans'    => 'boolean',
        'undo'             => 'array',
        'approved_at'      => 'datetime',
        'executed_at'      => 'datetime',
        'closed_at'        => 'datetime',
    ];

    /**
     * القسم الذي كان فيه الموظف في التاريخ، لمن نُقل بعده فقط
     *
     * @param array<int, int> $employeeIds
     * @return array<int, int> معرّف الموظف => معرّف القسم
     */
    public static function departmentsBeforeLaterMoves(array $employeeIds, string $date): array
    {
        return self::query()
            ->where('status', EmployeeActionStatus::Executed)
            ->whereIn('employee_id', $employeeIds)
            ->where('effective_date', '>', $date)
            ->whereNotNull('from_department_id')
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            // الترتيب تنازلي: يبقى لكل موظف أول قرار بعد التاريخ، والقسم قبله هو قسمه يومها
            ->pluck('from_department_id', 'employee_id')
            ->all();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', EmployeeActionStatus::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, EmployeeActionStatus::OPEN, true);
    }

    /**
     * الموظف ولو كان متدرباً أو مؤرشفاً: القرار سجل لا يختفي معه
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScope('exclude_interns')->withTrashed();
    }

    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_department_id')->withTrashed();
    }

    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_department_id')->withTrashed();
    }

    public function fromPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'from_position_id')->withTrashed();
    }

    public function toPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'to_position_id')->withTrashed();
    }

    public function fromManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_manager_id')->withTrashed();
    }

    public function toManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_manager_id')->withTrashed();
    }

    public function teamManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'team_manager_id')->withTrashed();
    }

    public function fromContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'from_contract_id');
    }

    public function toContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'to_contract_id');
    }

    public function payrollInput(): BelongsTo
    {
        return $this->belongsTo(PayrollInput::class, 'payroll_input_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
