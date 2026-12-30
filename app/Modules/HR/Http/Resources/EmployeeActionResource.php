<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\EmployeeActionType;
use App\Modules\HR\Models\Contract;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Services\EmployeeActionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * القرار وتغييراته جاهزة للعرض (من ← إلى). الراتب والمكافأة لمن يرى العقود، ولمن يعتمد القرار.
 *
 * @mixin EmployeeAction
 */
class EmployeeActionResource extends JsonResource
{
    /**
     * العلاقات التي يعرضها القرار
     */
    public const RELATIONS = [
        'employee', 'fromDepartment', 'toDepartment', 'fromPosition', 'toPosition',
        'fromManager', 'toManager', 'teamManager', 'creator', 'approver', 'closer',
    ];

    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isOwnFile = $this->employee?->user_id !== null && $this->employee->user_id === $user->id;
        $approves = $user->can('approve', EmployeeAction::class) && ! $isOwnFile;
        $seesSalary = $approves || $user->can('viewAny', Contract::class);

        return [
            'id'                => $this->id,
            'number'            => $this->number,
            'type'              => $this->type->value,
            'type_label'        => $this->type->label(),
            'status'            => $this->status->value,
            'status_label'      => $this->status->label(),
            'employee'          => [
                'id'              => $this->employee?->id,
                'name'            => $this->employee?->full_name,
                'employee_number' => $this->employee?->employee_number,
            ],
            'effective_date'    => $this->effective_date->toDateString(),
            'execute_on'        => $this->execute_on->toDateString(),
            'exit_reason_label' => $this->exit_reason?->label(),
            'reason'            => $this->reason,
            'changes'           => $this->changes($seesSalary),
            'gratuity_amount'   => $seesSalary ? $this->gratuity_amount : null,
            'deducts_loans'     => $this->deducts_loans,
            'ends_supervision'  => $this->ends_supervision,
            'team_manager_name' => $this->teamManager?->full_name,
            'switches_account'  => $this->switches_account,
            'created_by_name'   => $this->creator?->full_name,
            'created_at'        => $this->created_at?->toDateString(),
            'approved_by_name'  => $this->approver?->full_name,
            'approved_at'       => $this->approved_at?->toDateString(),
            'executed_at'       => $this->executed_at?->toDateString(),
            'execution_error'   => $this->execution_error,
            'closed_by_name'    => $this->closer?->full_name,
            'closed_at'         => $this->closed_at?->toDateString(),
            'close_reason'      => $this->close_reason,
            'can'               => [
                'approve' => $approves && $this->status === EmployeeActionStatus::Pending,
                'execute' => $approves && $this->status === EmployeeActionStatus::Approved && $this->execute_on->lte(today()),
                'cancel'  => $this->canBeCancelled() && $user->can('cancel', $this->resource)
                    && (! $isOwnFile || $this->status === EmployeeActionStatus::Pending),
            ],
        ];
    }

    /**
     * التنفيذ يُلغى من قراره التأديبي إذا كان فصلاً تأديبياً، والإلغاء لآخر قرار فقط
     */
    private function canBeCancelled(): bool
    {
        return $this->isOpen() || (
            $this->status === EmployeeActionStatus::Executed
            && $this->disciplinary_action_id === null
            && app(EmployeeActionService::class)->isLatest($this->resource)
        );
    }

    /**
     * @return array<int, array{label: string, from: string|float|null, to: string|float|null, is_money: bool}>
     */
    private function changes(bool $seesSalary): array
    {
        $changes = [];
        $add = static function (string $label, mixed $from, mixed $to, bool $isMoney = false) use (&$changes): void {
            $changes[] = ['label' => $label, 'from' => $from, 'to' => $to, 'is_money' => $isMoney];
        };

        if ($this->from_department_id !== $this->to_department_id) {
            $add('القسم', $this->fromDepartment?->name, $this->toDepartment?->name);
        }

        if ($this->from_position_id !== $this->to_position_id) {
            $add('الوظيفة', $this->fromPosition?->name, $this->toPosition?->name);
        }

        if ($this->from_manager_id !== $this->to_manager_id) {
            $add('المدير المباشر', $this->fromManager?->full_name, $this->toManager?->full_name);
        }

        if ($seesSalary && $this->to_salary !== null) {
            $add('الراتب الأساسي', $this->from_salary, $this->to_salary, true);
        }

        if (in_array($this->type, [EmployeeActionType::Termination, EmployeeActionType::Reinstatement], true)) {
            $add('الحالة', $this->from_status?->label(), $this->to_status?->label());
        }

        return $changes;
    }
}
