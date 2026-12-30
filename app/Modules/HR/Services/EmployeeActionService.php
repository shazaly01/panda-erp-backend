<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Models\User;
use App\Modules\Core\Services\SequenceService;
use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\EmployeeActionType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\ExitReason;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAction;
use App\Modules\HR\Models\EmployeeDisciplinaryAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * دورة القرار الوظيفي: تسجيل ثم اعتماد ثم تنفيذ في موعده، أو رفض أو إلغاء.
 * للموظف قرار مفتوح واحد في الوقت نفسه، ولا يعتمد أحد قراراً يخص ملفه.
 */
class EmployeeActionService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly EmployeeActionEffects $effects,
    ) {}

    /**
     * @param array<string, mixed> $data بيانات SaveEmployeeActionRequest
     */
    public function submit(Employee $employee, array $data, User $user, bool $approve): EmployeeAction
    {
        return DB::transaction(function () use ($employee, $data, $user, $approve): EmployeeAction {
            $employee = $this->lockEmployee($employee->id);

            if ($employee->actions()->open()->exists()) {
                throw ValidationException::withMessages(['action' => ['للموظف قرار لم يكتمل بعد. أكمله أو ألغه أولاً.']]);
            }

            $action = $this->draft($employee, $data);
            $this->assertValid($action, $employee);

            $action->fill([
                'number'     => $this->sequenceService->generateNumber('hr_employee_action'),
                'status'     => EmployeeActionStatus::Pending,
                'created_by' => $user->id,
            ])->save();

            return $approve ? $this->approve($action, $user) : $action;
        });
    }

    /**
     * الاعتماد، والتنفيذ فوراً إذا حان موعده. ما يمنع التنفيذ (كعهدة لم تُستلم) لا يمنع الاعتماد.
     */
    public function approve(EmployeeAction $action, User $user): EmployeeAction
    {
        return DB::transaction(function () use ($action, $user): EmployeeAction {
            [$action, $employee] = $this->lock($action);
            $this->assertNotOwnFile($employee, $user);

            if ($action->status !== EmployeeActionStatus::Pending) {
                throw ValidationException::withMessages(['action' => ['هذا القرار ليس بانتظار الاعتماد.']]);
            }

            $this->assertValid($action, $employee);

            $action->fill([
                'status'      => EmployeeActionStatus::Approved,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();

            if ($action->type === EmployeeActionType::Termination) {
                $this->effects->prepareLastPay($action, $employee);
            }

            if ($action->execute_on->lte(today())) {
                $this->tryExecute($action);
            }

            return $action->refresh();
        });
    }

    public function reject(EmployeeAction $action, User $user, string $reason): EmployeeAction
    {
        return DB::transaction(function () use ($action, $user, $reason): EmployeeAction {
            [$action, $employee] = $this->lock($action);
            $this->assertNotOwnFile($employee, $user);

            if ($action->status !== EmployeeActionStatus::Pending) {
                throw ValidationException::withMessages(['action' => ['هذا القرار ليس بانتظار الاعتماد.']]);
            }

            return $this->close($action, EmployeeActionStatus::Rejected, $user->id, $reason);
        });
    }

    /**
     * الإلغاء: طلب لم يُعتمد، أو معتمد ينتظر موعده، أو آخر قرار نُفذ للموظف
     */
    public function cancel(EmployeeAction $action, ?User $user, string $reason): EmployeeAction
    {
        return DB::transaction(function () use ($action, $user, $reason): EmployeeAction {
            [$action, $employee] = $this->lock($action);

            if (! $action->isOpen() && $action->status !== EmployeeActionStatus::Executed) {
                throw ValidationException::withMessages(['action' => ['هذا القرار منتهٍ من قبل.']]);
            }

            if ($user !== null && $action->status !== EmployeeActionStatus::Pending) {
                $this->assertNotOwnFile($employee, $user);
            }

            if ($user !== null && $action->disciplinary_action_id !== null) {
                throw ValidationException::withMessages(['action' => ['هذا فصل تأديبي، فيُلغى من سجل الجزاءات.']]);
            }

            if ($action->status === EmployeeActionStatus::Executed && ! $this->isLatest($action)) {
                throw ValidationException::withMessages(['action' => ['يُلغى آخر قرار نُفذ للموظف فقط، ودون قرار آخر مفتوح.']]);
            }

            $this->effects->revert($action, $employee);

            return $this->close($action, EmployeeActionStatus::Cancelled, $user?->id, $reason);
        });
    }

    /**
     * تنفيذ قرار معتمد حان موعده. عند وجود مانع يُسجل على القرار ويُعاد للمستخدم.
     */
    public function execute(EmployeeAction $action): EmployeeAction
    {
        if ($action->execute_on->gt(today())) {
            throw ValidationException::withMessages(['action' => ["موعد التنفيذ {$action->execute_on->toDateString()}."]]);
        }

        if (! $this->tryExecute($action)) {
            throw ValidationException::withMessages(['action' => [$action->execution_error]]);
        }

        return $action->refresh();
    }

    /**
     * تنفيذ كل ما حان موعده (المهمة المجدولة). قرار متعثر لا يوقف غيره.
     *
     * @return array{executed: int, blocked: int}
     */
    public function executeDue(): array
    {
        $counts = ['executed' => 0, 'blocked' => 0];

        $due = EmployeeAction::query()
            ->where('status', EmployeeActionStatus::Approved)
            ->where('execute_on', '<=', today()->toDateString())
            ->orderBy('execute_on')->orderBy('id')
            ->get();

        foreach ($due as $action) {
            try {
                $counts[$this->tryExecute($action) ? 'executed' : 'blocked']++;
            } catch (Throwable $e) {
                report($e);
                $action->update(['execution_error' => 'حدث خطأ غير متوقع أثناء التنفيذ. راجع الدعم الفني.']);
                $counts['blocked']++;
            }
        }

        return $counts;
    }

    /**
     * الفصل بقرار تأديبي: ينفذ فوراً ويلغي أي قرار مفتوح للموظف. آخر يوم عمل هو تاريخ المخالفة.
     */
    public function dismiss(EmployeeDisciplinaryAction $disciplinary, ?int $userId): void
    {
        DB::transaction(function () use ($disciplinary, $userId): void {
            $employee = $this->lockEmployee($disciplinary->employee_id);

            if ($employee === null || $employee->status?->hasLeft()) {
                return;
            }

            $open = $employee->actions()->open()->first();

            if ($open !== null) {
                $this->cancel($open, null, "أُلغي تلقائياً لصدور فصل تأديبي بالقرار {$disciplinary->number}");
                $employee->refresh();
            }

            $action = $this->draft($employee, [
                'type'             => EmployeeActionType::Termination->value,
                'effective_date'   => $disciplinary->violation_date->toDateString(),
                'exit_reason'      => ExitReason::Dismissal->value,
                'reason'           => mb_substr("فصل تأديبي بالقرار {$disciplinary->number}" . ($disciplinary->reason ? ": {$disciplinary->reason}" : ''), 0, 500),
            ]);

            $action->fill([
                'number'                 => $this->sequenceService->generateNumber('hr_employee_action'),
                'status'                 => EmployeeActionStatus::Approved,
                'execute_on'             => today()->toDateString(),
                'disciplinary_action_id' => $disciplinary->id,
                'created_by'             => $userId,
                'approved_by'            => $userId,
                'approved_at'            => now(),
            ])->save();

            $this->effects->prepareLastPay($action, $employee);
            $this->perform($action, $employee);
        });
    }

    /**
     * إلغاء الفصل عند إلغاء القرار التأديبي. إذا صدر للموظف قرار بعده (كإعادته للخدمة) فوضعه الحالي هو الصحيح.
     *
     * @return bool هل خروج الموظف مسجل في قرار وظيفي؟ (الفصل الأقدم من هذه الميزة ليس له قرار)
     */
    public function undoDismissal(EmployeeDisciplinaryAction $disciplinary, ?int $userId, string $reason): bool
    {
        $action = EmployeeAction::query()->where('disciplinary_action_id', $disciplinary->id)->first();

        if ($action?->status === EmployeeActionStatus::Executed && $this->isLatest($action)) {
            $this->cancel($action, null, mb_substr("إلغاء القرار التأديبي {$disciplinary->number}: {$reason}", 0, 255));
            $action->update(['closed_by' => $userId]);
        }

        // من كان خارج الخدمة قبل الجزاء بقرار آخر لا يعود بإلغاء الجزاء
        return $action !== null || EmployeeAction::query()
            ->where('employee_id', $disciplinary->employee_id)
            ->where('type', EmployeeActionType::Termination)
            ->where('status', EmployeeActionStatus::Executed)
            ->exists();
    }

    public function isLatest(EmployeeAction $action): bool
    {
        return ! EmployeeAction::query()
            ->where('employee_id', $action->employee_id)
            ->whereKeyNot($action->id)
            ->where(fn ($query) => $query
                ->open()
                ->orWhere(fn ($executed) => $executed
                    ->where('status', EmployeeActionStatus::Executed)
                    ->where('id', '>', $action->id)))
            ->exists();
    }

    /**
     * القرار قبل حفظه: الوضع الحالي، وما سيصبح عليه
     *
     * @param array<string, mixed> $data
     */
    private function draft(Employee $employee, array $data): EmployeeAction
    {
        $type = EmployeeActionType::from($data['type']);
        $contract = $employee->currentContract()->first();
        $isExit = $type === EmployeeActionType::Termination;
        $exitReason = $isExit ? ExitReason::from($data['exit_reason']) : null;
        $id = static fn (string $key, ?int $default = null): ?int => isset($data[$key]) ? (int) $data[$key] : $default;

        $action = new EmployeeAction([
            'type'               => $type,
            'employee_id'        => $employee->id,
            'effective_date'     => $data['effective_date'],
            'exit_reason'        => $exitReason,
            'reason'             => $data['reason'] ?? null,
            'from_department_id' => $employee->department_id,
            'to_department_id'   => $isExit ? $employee->department_id : $id('to_department_id', $employee->department_id),
            'from_position_id'   => $employee->position_id,
            'to_position_id'     => $isExit ? $employee->position_id : $id('to_position_id', $employee->position_id),
            'from_manager_id'    => $employee->manager_id,
            'to_manager_id'      => $isExit ? $employee->manager_id : $id('to_manager_id', $employee->manager_id),
            'from_status'        => $employee->status,
            'to_status'          => match ($type) {
                EmployeeActionType::Termination   => $exitReason->employeeStatus(),
                EmployeeActionType::Reinstatement => EmployeeStatus::InService,
                default                           => $employee->status,
            },
            'from_salary'        => $contract?->basic_salary,
            'to_salary'          => $type === EmployeeActionType::Promotion ? ($data['to_salary'] ?? null) : null,
            'from_contract_id'   => $contract?->id,
            // من ترك العمل لا يبقى مشرفاً على قسم
            'ends_supervision'   => $isExit || ($type !== EmployeeActionType::Reinstatement && ($data['ends_supervision'] ?? false)),
            'team_manager_id'    => $type === EmployeeActionType::Reinstatement ? null : $id('team_manager_id'),
            'switches_account'   => ($isExit || $type === EmployeeActionType::Reinstatement) && ($data['switches_account'] ?? false),
            'deducts_loans'      => $isExit && ($data['deducts_loans'] ?? false),
            'gratuity_amount'    => $isExit ? ($data['gratuity_amount'] ?? null) : null,
        ]);

        // آخر يوم عمل يوم كامل، فالخروج في اليوم التالي له
        $action->execute_on = $isExit ? $action->effective_date->copy()->addDay() : $action->effective_date;

        return $action;
    }

    private function assertValid(EmployeeAction $action, Employee $employee): void
    {
        $hasLeft = (bool) $employee->status?->hasLeft();

        if ($hasLeft !== ($action->type === EmployeeActionType::Reinstatement)) {
            throw ValidationException::withMessages(['type' => [$hasLeft
                ? 'الموظف خارج الخدمة. المتاح له «إعادة للخدمة» فقط.'
                : 'الموظف في الخدمة، فلا حاجة لإعادته.']]);
        }

        $date = $action->effective_date->toDateString();

        if ($employee->join_date !== null && $date < $employee->join_date->toDateString()) {
            throw ValidationException::withMessages(['effective_date' => ["التاريخ قبل تعيين الموظف ({$employee->join_date->toDateString()})."]]);
        }

        $previous = $employee->actions()->where('status', EmployeeActionStatus::Executed)->latest('effective_date')->first();

        if ($previous !== null && $date < $previous->effective_date->toDateString()) {
            throw ValidationException::withMessages(['effective_date' => [
                "التاريخ قبل آخر قرار للموظف ({$previous->number} في {$previous->effective_date->toDateString()}).",
            ]]);
        }

        foreach (['to_manager_id' => $action->to_manager_id, 'team_manager_id' => $action->team_manager_id] as $field => $managerId) {
            $this->assertManager($field, $managerId, $employee);
        }

        if ($action->type === EmployeeActionType::Transfer && $action->to_department_id === $employee->department_id) {
            throw ValidationException::withMessages(['to_department_id' => ['اختر قسماً غير قسم الموظف الحالي.']]);
        }

        if ($action->type === EmployeeActionType::Promotion) {
            $this->assertPromotion($action, $employee);
        }
    }

    private function assertPromotion(EmployeeAction $action, Employee $employee): void
    {
        if ($action->to_salary === null) {
            if ($action->to_position_id === $employee->position_id) {
                throw ValidationException::withMessages(['to_position_id' => ['اختر الوظيفة الجديدة أو اكتب الراتب الجديد.']]);
            }

            return;
        }

        $this->effects->assertSalaryCanStart($action, $employee);

        if ($action->to_salary <= (float) $action->from_salary) {
            throw ValidationException::withMessages(['to_salary' => ['الراتب الجديد يجب أن يكون أعلى من الحالي. اتركه فارغاً إذا لم يتغير.']]);
        }
    }

    private function assertManager(string $field, ?int $managerId, Employee $employee): void
    {
        // المدير الحالي الذي لم يغيّره القرار لا يُراجع هنا
        if ($managerId === null || ($field === 'to_manager_id' && $managerId === $employee->manager_id)) {
            return;
        }

        if ($managerId === $employee->id) {
            throw ValidationException::withMessages([$field => ['لا يكون الموظف مديراً لنفسه.']]);
        }

        $manager = Employee::query()->find($managerId);

        if ($manager === null || $manager->status?->hasLeft()) {
            throw ValidationException::withMessages([$field => ['المدير المختار ليس في الخدمة.']]);
        }
    }

    private function assertNotOwnFile(Employee $employee, User $user): void
    {
        if ($employee->user_id !== null && $employee->user_id === $user->id) {
            throw ValidationException::withMessages(['action' => ['هذا القرار يخص ملفك أنت، فيعتمده شخص آخر.']]);
        }
    }

    /**
     * @return bool هل نُفذ؟ عند المانع يُحفظ سببه ويبقى القرار معتمداً
     */
    private function tryExecute(EmployeeAction $action): bool
    {
        try {
            DB::transaction(function () use ($action): void {
                [$locked, $employee] = $this->lock($action);

                if ($locked->status !== EmployeeActionStatus::Approved) {
                    throw ValidationException::withMessages(['action' => ['هذا القرار ليس بانتظار التنفيذ.']]);
                }

                $this->perform($locked, $employee);
            });

            return true;
        } catch (ValidationException $e) {
            $action->refresh();

            if ($action->status === EmployeeActionStatus::Approved) {
                $action->update(['execution_error' => mb_substr($e->getMessage(), 0, 500)]);
            } else {
                $action->execution_error = $e->getMessage();
            }

            return false;
        }
    }

    private function perform(EmployeeAction $action, Employee $employee): void
    {
        $this->effects->apply($action, $employee);

        $action->fill([
            'status'          => EmployeeActionStatus::Executed,
            'executed_at'     => now(),
            'execution_error' => null,
        ])->save();
    }

    private function close(EmployeeAction $action, EmployeeActionStatus $status, ?int $userId, string $reason): EmployeeAction
    {
        $action->update([
            'status'          => $status,
            'execution_error' => null,
            'closed_by'       => $userId,
            'closed_at'       => now(),
            'close_reason'    => mb_substr(trim($reason), 0, 255),
        ]);

        return $action;
    }

    /**
     * قفل القرار وموظفه: الموظف أولاً كما في التسجيل، فلا يتعارض طلبان على الموظف نفسه
     *
     * @return array{0: EmployeeAction, 1: Employee}
     */
    private function lock(EmployeeAction $action): array
    {
        $employee = $this->lockEmployee($action->employee_id);

        if ($employee === null) {
            throw ValidationException::withMessages(['action' => ['ملف الموظف مؤرشف.']]);
        }

        return [EmployeeAction::query()->lockForUpdate()->findOrFail($action->id), $employee];
    }

    private function lockEmployee(int $employeeId): ?Employee
    {
        return Employee::withInterns()->lockForUpdate()->find($employeeId);
    }
}
