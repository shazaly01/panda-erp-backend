<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Payroll;

use App\Modules\HR\Models\PayrollInput;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePayrollInputRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'salary_rule_id' => ['sometimes', 'nullable', 'integer', 'exists:salary_rules,id'],
            'type'           => [
                'sometimes',
                'required',
                'in:bonus,penalty,allowance,deduction',
            ],
            'amount'         => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'date'           => ['sometimes', 'required', 'date'],
            'reason'         => ['sometimes', 'required', 'string', 'max:255'],
        ];
    }

    /**
     * التحقق من توافق قاعدة الراتب مع نوع الحركة بعد دمج القيم المعدلة مع القيم الحالية للحركة
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                $current = $this->route('payroll_input');
                $current = $current instanceof PayrollInput ? $current : null;

                $type = $this->has('type') ? $this->input('type') : $current?->type;
                $ruleId = $this->has('salary_rule_id') ? $this->input('salary_rule_id') : $current?->salary_rule_id;

                $message = StorePayrollInputRequest::ruleCompatibilityError($ruleId, $type);
                if ($message !== null) {
                    $validator->errors()->add('salary_rule_id', $message);
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'type.in'    => 'نوع الحركة غير صحيح. الأنواع المسموحة هي: حافز، جزاء، بدل، استقطاع.',
            'amount.min' => 'يجب أن يكون المبلغ أكبر من صفر.',
        ];
    }
}
