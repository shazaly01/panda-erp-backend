<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\EmployeeAction;

use App\Modules\HR\Enums\EmployeeActionType;
use App\Modules\HR\Enums\ExitReason;
use App\Modules\HR\Models\Contract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * تسجيل قرار وظيفي. ما يعتمد على وضع الموظف (قسمه وعقده وقراراته) تفحصه الخدمة.
 */
class SaveEmployeeActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isExit = $this->input('type') === EmployeeActionType::Termination->value;
        $department = Rule::exists('departments', 'id')->withoutTrashed();
        $manager = Rule::exists('employees', 'id')->withoutTrashed();

        return [
            'type'             => ['required', Rule::enum(EmployeeActionType::class)],
            'effective_date'   => ['required', 'date_format:Y-m-d', 'before_or_equal:' . today()->addYear()->toDateString()],
            'reason'           => ['nullable', 'string', 'max:500'],
            'approve'          => ['boolean'],

            'to_department_id' => [Rule::requiredIf($this->input('type') === EmployeeActionType::Transfer->value), 'nullable', 'integer', $department],
            'to_position_id'   => ['nullable', 'integer', Rule::exists('positions', 'id')->withoutTrashed()],
            'to_manager_id'    => ['nullable', 'integer', $manager],
            // الراتب من العقد، فيحتاج صلاحية العقود
            'to_salary'        => ['nullable', 'numeric', 'min:0', 'max:9999999999', Rule::prohibitedIf(! $this->user()->can('create', Contract::class))],
            'ends_supervision' => ['boolean'],
            'team_manager_id'  => ['nullable', 'integer', $manager],
            'switches_account' => ['boolean'],

            'exit_reason'      => [Rule::requiredIf($isExit), 'nullable', Rule::enum(ExitReason::class)],
            'gratuity_amount'  => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'deducts_loans'    => ['boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'type'             => 'نوع القرار',
            'effective_date'   => $this->input('type') === EmployeeActionType::Termination->value ? 'آخر يوم عمل' : 'تاريخ السريان',
            'reason'           => 'السبب',
            'to_department_id' => 'القسم الجديد',
            'to_position_id'   => 'الوظيفة الجديدة',
            'to_manager_id'    => 'المدير المباشر',
            'to_salary'        => 'الراتب الجديد',
            'team_manager_id'  => 'مدير الفريق الجديد',
            'exit_reason'      => 'سبب إنهاء الخدمة',
            'gratuity_amount'  => 'مكافأة نهاية الخدمة',
        ];
    }
}
