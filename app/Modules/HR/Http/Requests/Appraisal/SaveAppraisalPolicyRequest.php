<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Appraisal;

use App\Modules\HR\Models\AppraisalPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveAppraisalPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $deduction = ['required', 'numeric', 'min:0', 'max:100'];

        return [
            'supervisor_weight'    => ['required', 'integer', 'min:0', 'max:100'],
            'system_weight'        => ['required', 'integer', 'min:0', 'max:100'],
            'manager_weight'       => ['required', 'integer', 'min:0', 'max:100'],
            'supervisor_frequency' => ['required', Rule::in([AppraisalPolicy::FREQUENCY_DAILY, AppraisalPolicy::FREQUENCY_MONTHLY])],
            'manager_points'       => ['required', 'array', 'min:1', 'max:5'],
            'manager_points.*'     => ['required', 'string', 'max:100', 'distinct'],
            'uses_attendance'      => ['required', 'boolean'],
            'uses_penalties'       => ['required', 'boolean'],
            'late_deduction'       => $deduction,
            'absence_deduction'    => $deduction,
            'warning_deduction'    => $deduction,
            'penalty_deduction'    => $deduction,
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->integer('supervisor_weight') + $this->integer('system_weight') + $this->integer('manager_weight') !== 100) {
                $validator->errors()->add('weights', 'مجموع الأوزان يجب أن يكون 100.');
            }

            if ($this->integer('system_weight') > 0 && ! $this->boolean('uses_attendance') && ! $this->boolean('uses_penalties')) {
                $validator->errors()->add('system_weight', 'اختر الحضور أو الجزاءات، أو أغلق جزء النظام.');
            }
        });
    }

    public function attributes(): array
    {
        return [
            'supervisor_weight' => 'وزن المشرف',
            'system_weight'     => 'وزن النظام',
            'manager_weight'    => 'وزن المدير',
            'manager_points'    => 'نقاط المدير',
            'manager_points.*'  => 'اسم النقطة',
            'late_deduction'    => 'خصم التأخير',
            'absence_deduction' => 'خصم الغياب',
            'warning_deduction' => 'خصم الإنذار',
            'penalty_deduction' => 'خصم الجزاء المالي',
        ];
    }
}
